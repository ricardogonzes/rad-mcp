<?php
/*
 * Ejecutor (worker.php): corre UNA acción de UN usuario sobre UN módulo dentro
 * de un proceso PHP limpio, con la sesión RAD del usuario y pasando por el
 * router modules.php y el motor CRUD real (modules/phpRAD/RAD_*.php).
 *
 * Para leer los datos sin pintar HTML, worker.php antepone al include_path la
 * carpeta overlay/: cuando el módulo generado hace
 *   include("modules/phpRAD/RAD_sql.php");
 * PHP encuentra primero overlay/modules/phpRAD/RAD_sql.php, que incluye el
 * fichero real del núcleo por su ruta absoluta y después llama a mcpw_hook().
 * Así se ejecutan exactamente RAD_common (hooks common, permisos por perfil,
 * defaultfilter), RAD_sql (filtros de búsqueda), RAD_insert/update/delete
 * (hooks pre/post, defaults, validaciones, converttosql, triggers y log), y el
 * MCP solo recoge el resultado. El núcleo de RAD no se modifica.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }
if (!defined('MCP_WORKER_MARK')) define('MCP_WORKER_MARK', "\n@@MCP-RESULT@@");

/* --------------------------------------------------------------- estado */

function &mcpw_state() {
	return $GLOBALS['__MCP'];
}

function mcpw_init($in) {
	$GLOBALS['__MCP'] = array('in' => $in, 'verified' => false, 'done' => false, 'ok' => false,
		'result' => null, 'error' => null, 'action' => '', 'job' => null, 'args' => array(),
		'mod' => null, 'sql_done' => false, 'rows' => array(), 'keys' => array(), 'emitted' => false);
	register_shutdown_function('mcpw_shutdown');
}

function mcpw_finish($result) {
	$S =& mcpw_state();
	$S['done'] = true; $S['ok'] = true; $S['result'] = $result;
	exit;
}

function mcpw_fail($msg) {
	$S =& mcpw_state();
	$S['done'] = true; $S['ok'] = false; $S['error'] = $msg;
	exit;
}

function mcpw_emit($data) {
	$S =& mcpw_state();
	if ($S['emitted']) return;
	$S['emitted'] = true;
	if (!headers_sent()) {
		header_remove();
		http_response_code(200);
		header('Content-Type: application/json; charset=utf-8');
	}
	echo MCP_WORKER_MARK.mcp_json($data);
}

function mcpw_shutdown() {
	$S =& mcpw_state();
	$out = '';
	while (ob_get_level() > 0) $out = ob_get_clean().$out;
	if (!$S['verified']) { mcpw_emit(array('ok' => false, 'error' => 'forbidden')); return; }
	$msgs = mcpw_extract_messages($out);
	if (!$S['done'] && in_array($S['action'], array('create', 'update', 'delete', 'putfile', 'rmfile'), true)) {
		mcpw_collect_write($msgs, true);
	}
	$fatal = error_get_last();
	$fatal = $fatal && in_array($fatal['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true);
	if (!$S['done'] && !$fatal && in_array($S['action'], array('gen_form', 'gen_write'), true)) mcpw_dev_shutdown($out);
	if (!$S['done'] && $S['action'] === 'view' && !$fatal && !mcpw_output_denied($out)) {
		$S['done'] = true; $S['ok'] = true;
		$S['result'] = array('text' => mcp_html2text($out, (int)mcp_cfg('view_max_chars', 20000)));
	}
	if (!$S['done']) {
		$err = error_get_last();
		if ($err && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
			error_log('RAD MCP worker: '.$err['message'].' en '.$err['file'].':'.$err['line']);
			$S['error'] = 'Error interno de RAD al ejecutar el módulo.';
		} elseif (mcpw_output_denied($out)) {
			$S['error'] = 'Acceso denegado: RAD no permite a este usuario abrir el módulo.';
		} else {
			$S['error'] = $msgs ? implode(' ', $msgs) : 'RAD no completó la acción.';
		}
		$S['ok'] = false;
	}
	$r = array('ok' => (bool)$S['ok']);
	if ($S['ok']) $r['result'] = $S['result']; else $r['error'] = mcp_safe_msg($S['error'], 500);
	if ($msgs) $r['messages'] = array_values(array_unique($msgs));
	mcpw_emit($r);
}

/* Mensajes que RAD saca por pantalla con alert(), error() o RAD_die(). */
function mcpw_extract_messages($out) {
	$m = array();
	if (preg_match_all("/alert\\('((?:[^'\\\\]|\\\\.)*)'\\)/s", $out, $mm)) {
		foreach ($mm[1] as $s) {
			$s = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function ($x) {
				return mb_convert_encoding(pack('n', hexdec($x[1])), 'UTF-8', 'UTF-16BE'); }, $s);
			$s = str_replace(array("\\n", "\\'", '\\"'), array(' ', "'", '"'), $s);
			$s = rtrim(mcp_safe_msg($s), '.');
			if ($s !== '') $m[] = $s;
		}
	}
	if (preg_match('#([^>]{3,300})\n<br><br><ul><a href=#', $out, $x)) {
		$s = mcp_safe_msg($x[1]);
		if ($s !== '') $m[] = $s;
	}
	return $m;
}

function mcpw_output_denied($out) {
	foreach (array('_RESTRICTEDAREA', '_ACCESSDENIED') as $c) {
		if (defined($c) && constant($c) !== '' && strpos($out, constant($c)) !== false) return true;
	}
	return strpos($out, 'IP no permitted') !== false;
}

/* ------------------------------------------------------- tras mainfile */

function mcpw_after_boot() {
	$S =& mcpw_state();
	while (ob_get_level() > 0) ob_end_clean();
	ob_start();
	error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED & ~E_STRICT);
	ini_set('display_errors', '0');
	if (empty($GLOBALS['RAD_dbi']) || !($GLOBALS['RAD_dbi'] instanceof mysqli)) exit;
	mysqli_report(MYSQLI_REPORT_OFF);

	// 1. Firma HMAC, caducidad y nonce de un solo uso.
	$in = $S['in'];
	$secret = mcp_tables_installed() ? mcp_setting('worker_secret') : null;
	if (!$secret || !is_string($in['p']) || !is_string($in['s'])
		|| !hash_equals(hash_hmac('sha256', $in['p'], $secret), $in['s'])) exit;
	$p = json_decode(base64_decode($in['p']), true);
	if (!is_array($p) || (int)$p['v'] !== 1 || abs(time() - (int)$p['ts']) > 60) exit;
	if (!preg_match('/^[0-9a-f]{32}$/', (string)$p['nonce'])) exit;
	$r = mcp_exec('INSERT IGNORE INTO mcp_nonce (nonce, expires_at) VALUES (?, ?)', 'ss', array($p['nonce'], mcp_dt(time() + 300)));
	if (!$r || $r['affected'] !== 1) exit;
	$S['verified'] = true;

	// 2. IP real del cliente para RAD (getenv/REMOTE_ADDR: RAD_onlyIP, logs).
	$ip = (string)$p['ip'];
	if (filter_var($ip, FILTER_VALIDATE_IP)) {
		$_SERVER['REMOTE_ADDR'] = $ip;
		$GLOBALS['REMOTE_ADDR'] = $ip;
		if (function_exists('apache_setenv')) @apache_setenv('REMOTE_ADDR', $ip);
		@putenv('REMOTE_ADDR='.$ip);
	}

	// 3. Sesión RAD del usuario (construida por mcp.php como usercontrol.php).
	$sess = $p['session'];
	if (!is_array($sess) || empty($sess['SESSION_user'])) mcpw_fail('Sesión de usuario no válida.');
	foreach ($sess as $k => $v) {
		if (!is_string($k) || strncmp($k, 'SESSION_', 8) !== 0) continue;
		setSessionVar($k, is_scalar($v) ? (string)$v : '', 0);
	}
	if (base64_decode(getSessionVar('SESSION_user')) !== (string)$p['usuario']) mcpw_fail('Sesión de usuario no válida.');

	// 4. Trabajo.
	$job = $p['job'];
	$S['job'] = $job;
	$S['action'] = isset($job['action']) ? (string)$job['action'] : '';
	$S['args'] = isset($job['args']) && is_array($job['args']) ? $job['args'] : array();
	$valid = array('ping', 'menu', 'describe', 'list_values', 'search', 'export', 'get', 'file', 'putfile', 'rmfile', 'create', 'update', 'delete', 'view');
	$valid = array_merge($valid, mcpw_dev_actions());
	if (!in_array($S['action'], $valid, true)) mcpw_fail('Acción no válida.');
	if ($S['action'] === 'ping') mcpw_finish(array('pong' => true, 'user' => base64_decode(getSessionVar('SESSION_user')),
		'admin' => is_admin() ? true : false, 'remote_addr' => getenv('REMOTE_ADDR'), 'php' => PHP_VERSION));
	if ($S['action'] === 'menu') mcpw_finish(mcpw_menu(!empty($S['args']['include_hidden'])));
	if (in_array($S['action'], mcpw_dev_actions(), true)) { mcpw_dev_boot($job); return; }

	// 5. Módulo: siempre desde la tabla modulos (nunca V_dir/V_mod del cliente).
	$idmod = isset($job['idmod']) ? (int)$job['idmod'] : 0;
	$row = $idmod > 0 ? mcp_one('SELECT * FROM `'.mcp_const_mod('_DBT_MODULES', 'modulos').'` WHERE `'.mcp_const_mod('_DBF_M_IDMODULE', 'idmodulo').'`=?', 'i', array($idmod)) : null;
	if (!$row) mcpw_fail('Módulo inexistente.');
	$dir = (string)$row[mcp_const_mod('_DBF_M_DIR', 'directorio')];
	$file = (string)$row[mcp_const_mod('_DBF_M_FILE', 'fichero')];
	if ($dir === '' || $file === '' || !mcp_is_modname($dir) || !mcp_is_modname($file)) mcpw_fail('El módulo no tiene directorio y fichero válidos.');
	if (mcp_module_blocked($dir, $file) && !mcpw_dev_menu_allowed($job, $S['action'], $dir, $file)) mcpw_fail('Módulo no disponible por MCP.');
	$info = mcpw_module_file($dir, $file);
	if (!$info['file']) mcpw_fail('El fichero del módulo no existe.');
	$crud = $info['crud'];
	if ($S['action'] === 'view' && $crud) mcpw_fail('Es un módulo CRUD: usa describe_module, search y get_record.');
	if ($S['action'] !== 'view' && !$crud) mcpw_fail('No es un módulo CRUD generado: usa view_module.');
	$S['mod'] = array('idmod' => (int)$row[mcp_const_mod('_DBF_M_IDMODULE', 'idmodulo')], 'dir' => $dir, 'file' => $file,
		'title' => (string)$row[mcp_const_mod('_DBF_M_ITEMMENU', 'literalmenu')]);

	// 6. Parámetros de control (los únicos que existen antes de RAD_common).
	$func = array('describe' => 'browse', 'list_values' => 'browse', 'search' => 'search', 'export' => 'search',
		'get' => 'detail', 'file' => 'detail', 'putfile' => 'update', 'rmfile' => 'update', 'create' => 'insert', 'update' => 'update', 'delete' => 'delete', 'view' => '');
	$params = array('V_dir' => $dir, 'V_mod' => $file, 'V_idmod' => (string)$S['mod']['idmod'],
		'name' => $dir, 'file' => $file, 'idmod' => (string)$S['mod']['idmod']);
	if ($S['action'] !== 'view') $params['func'] = $func[$S['action']];
	$params['headeroff'] = 'x'; $params['footeroff'] = 'x'; $params['menuoff'] = 'x'; $params['blocksoff'] = 'x';
	// Sub-listado: el hijo se filtra por el campo de enlace con V_roi, igual que RAD_subbrowse.php.
	if ($S['action'] === 'search' && isset($S['args']['link'])) {
		$lk = $S['args']['link'];
		if (!is_array($lk) || !mcp_is_ident(isset($lk['field']) ? $lk['field'] : '') || !mcp_key_ok(isset($lk['value']) ? $lk['value'] : ''))
			mcpw_fail('Enlace de sub-listado no válido.');
		$params['V_roi'] = $lk['field']."='".$lk['value']."'";
		$S['link'] = $lk['field'];
	}
	mcpw_inject($params, in_array($S['action'], array('create', 'update', 'delete', 'putfile', 'rmfile'), true));
	if ($crud) set_include_path(MCP_DIR.'/overlay'.PATH_SEPARATOR.'.'.PATH_SEPARATOR.get_include_path());
}

function mcp_const_mod($c, $d) { return defined($c) ? constant($c) : $d; }
function mcp_is_modname($s) { return is_string($s) && strlen($s) <= 128 && preg_match('/^[A-Za-z0-9_.-]+$/', $s) && strpos($s, '..') === false; }

/* Inyecta parámetros como lo haría mainfile.php con una petición web. */
function mcpw_inject($params, $post) {
	foreach ($params as $k => $v) {
		$_REQUEST[$k] = $v;
		if ($post) $_POST[$k] = $v; else $_GET[$k] = $v;
		$GLOBALS[$k] = $v;
	}
}

/* Mismo orden de búsqueda de fichero que modules.php. */
function mcpw_module_file($dir, $file) {
	$lang = getSessionVar('SESSION_lang');
	$cfg = getSessionVar('SESSION_cfg');
	$app = defined('_DEF_appname') ? _DEF_appname : '';
	$inst = defined('_DEF_appinstance') ? _DEF_appinstance : '';
	$cands = array(
		"modules/$dir-$lang/$file.$cfg.php", "modules/$dir-$lang/$file.$inst.php", "modules/$dir-$lang/$file.$app.php",
		"modules/$dir-$lang/$file.php", "modules/$dir-$lang/$file.htm", "modules/$dir-$lang/$file.html", "modules/$dir-$lang/$file",
		"modules/$dir/$file.$inst.php", "modules/$dir/$file.$app.php", "modules/$dir/$file.$cfg.php",
		"modules/$dir/$file.php", "modules/$dir/$file.htm", "modules/$dir/$file.html", "modules/$dir/$file");
	$found = '';
	foreach ($cands as $c) { if (is_file(MCP_DOCROOT.'/'.$c)) { $found = $c; break; } }
	$theme = getSessionVar('SESSION_theme');
	if ($found !== '' && $theme !== '' && is_file(MCP_DOCROOT.'/themes/'.$theme.'/'.$found)) $found = 'themes/'.$theme.'/'.$found;
	$crud = false;
	if ($found !== '' && substr($found, -4) === '.php') {
		$src = @file_get_contents(MCP_DOCROOT.'/'.$found, false, null, 0, 300000);
		// RAD 2.x: incluye RAD_common.php y define $fields[...]. RAD 3.x: RAD_campo(...) e include de RAD_modulo.php.
		$crud = $src !== false && (
			// (y el listado o el pie: contents/articulos usa RAD_common solo en un caso y es una página)
			(strpos($src, 'phpRAD/RAD_common.php') !== false && strpos($src, '$fields[') !== false
				&& (strpos($src, 'phpRAD/RAD_browse.php') !== false || strpos($src, 'phpRAD/RAD_foot.php') !== false))
			|| (strpos($src, 'phpRAD/RAD_modulo.php') !== false && strpos($src, 'RAD_campo(') !== false));
	}
	return array('file' => $found, 'crud' => $crud);
}

/* ---------------------------------------------------------- list_modules */

/* Módulos que el usuario puede abrir, con el cálculo del router (modules.php)
 * y, aparte, si salen en su menú lateral (mismo filtro que showmenus.php). */
function mcpw_menu($include_hidden) {
	$T = mcp_const_mod('_DBT_MODULES', 'modulos');
	$lang = getSessionVar('SESSION_lang');
	$device = getSessionVar('SESSION_device');
	$out = array();
	$rows = mcp_all("SELECT * FROM `$T` ORDER BY orden, grupomenu, literalmenu");
	// Grupos que pinta el menú (showmenus.php): los que tienen su fila de grupo
	// (sin fichero) activa, visible y permitida para el usuario.
	$groups = array();
	foreach ($rows as $r) {
		$g = trim((string)$r['grupomenu']);
		if ($g === '' || (string)$r['fichero'] !== '' || (string)$r['activo'] !== '1' || (string)$r['visible'] !== '1') continue;
		if (trim((string)$r['literalmenu']) !== '' && trim((string)$r['literalmenu']) !== $g) continue;
		if ($r['device'] != '' && $device != '' && strpos(','.$r['device'].',', ','.$device.',') === false) continue;
		if (verifyProfile($r['perfiles'], $r['publico'])) $groups[$g] = true;
	}
	foreach ($rows as $r) {
		$id = (int)$r['idmodulo']; $dir = (string)$r['directorio']; $file = (string)$r['fichero'];
		if ($dir === '' || $file === '') continue;                 // grupos de menú y enlaces
		if (!mcp_is_modname($dir) || !mcp_is_modname($file)) continue;
		if (mcp_module_blocked($dir, $file)) continue;
		$active = $r['activo'] === 'S' ? '1' : ($r['activo'] === 'N' ? '0' : (string)$r['activo']);
		if ($r['device'] != '' && $device != '' && strpos(','.$r['device'].',', ','.$device.',') === false) continue;
		if ($active === '0' && !is_admin()) continue;
		if (!(is_modulepermitted($id, $dir, $file) || is_admin())) continue;
		$in_menu = $active === '1' && (string)$r['visible'] === '1' && isset($groups[trim((string)$r['grupomenu'])])
			&& verifyProfile($r['perfiles'], $r['publico']);
		if (!$in_menu && !$include_hidden) continue;
		$info = mcpw_module_file($dir, $file);
		if (!$info['file']) continue;
		$g = $r['grupomenu']; $l = $r['literalmenu'];
		if ($lang !== '' && !empty($r['grupomenu_'.$lang])) $g = $r['grupomenu_'.$lang];
		if ($lang !== '' && !empty($r['literalmenu_'.$lang])) $l = $r['literalmenu_'.$lang];
		$out[] = array('idmod' => $id, 'module' => $dir.'/'.$file, 'group' => (string)$g, 'title' => (string)$l,
			'kind' => $info['crud'] ? 'crud' : 'page', 'in_menu' => $in_menu, 'active' => $active !== '0');
	}
	return array('modules' => $out);
}

/* ------------------------------------------------------------- campos */

function mcpw_is_filefield($f) {
	return (bool)preg_match('/^(file|image|img|imagen|foto|upload|uploadfile|fileupload|multiplefile|sign|firma)/i', $f->dtype)
		|| in_array($f->type, array('file', 'image'), true);
}
function mcpw_is_secret($f) {
	return in_array(strtolower($f->type), array('crypt', 'md5', 'password', 'base64pass', 'base64'), true)
		|| in_array(strtolower($f->dtype), array('crypt', 'md5', 'password'), true);
}
function mcpw_is_sub($f) { return $f->type === 'function' && strncmp((string)$f->extra, 'RAD_subbrowse', 13) === 0; }
function mcpw_is_multi($f) { return (bool)preg_match('/^(plistm|plistdbm|plistdbmtree|checkboxm|checkboxdbm|checkboxdbmtree|popupdbm|rlistm|rlistdbm)$/', $f->dtype); }
function mcpw_is_dblist($f) { return (bool)preg_match('/db/', $f->dtype) && (bool)preg_match('/^(plist|rlist|popup|bpopup|fpopup|fbpopup|checkbox)/', $f->dtype); }
function mcpw_is_list($f) { return (bool)preg_match('/^(plist|plistm|rlist|rlistm|checkbox|checkboxm)$/', $f->dtype); }
function mcpw_table() { return isset($GLOBALS['V_tablename']) && $GLOBALS['V_tablename'] !== '' ? $GLOBALS['V_tablename'] : $GLOBALS['tablename']; }

function mcpw_hidden($f) {
	if ($f->name === '' || $f->name === null) return true;
	if (mcp_field_blocked(mcpw_table(), $f->name) || mcp_field_blocked($GLOBALS['tablename'], $f->name)) return true;
	if (mcpw_is_secret($f)) return true;
	// Campo apagado con RAD_fieldoff / RAD_delField.
	if ($f->nodetail && $f->noedit && $f->nonew && $f->noinsert && $f->noupdate && !$f->browsable && !$f->searchable) return true;
	return false;
}
function mcpw_is_column($f) { return $f->type !== 'function' && !mcpw_is_sub($f); }
function mcpw_visible($f) { return !mcpw_hidden($f) && mcpw_is_column($f) && !$f->nodetail; }
function mcpw_ro_cfg($f) {
	return mcp_field_readonly(mcpw_table(), $f->name) || mcp_field_readonly($GLOBALS['tablename'], $f->name);
}
function mcpw_can_create($f) {
	return !mcpw_hidden($f) && mcpw_is_column($f) && $f->dtype !== 'auto_increment' && $f->type !== 'auto_increment'
		&& !$f->readonly && !$f->nonew && !$f->noinsert && !mcpw_is_filefield($f) && !mcpw_ro_cfg($f);
}
function mcpw_can_update($f) {
	return !mcpw_hidden($f) && mcpw_is_column($f) && $f->dtype !== 'auto_increment' && $f->type !== 'auto_increment'
		&& !$f->readonly && !$f->noedit && !$f->noupdate && !mcpw_is_filefield($f) && !mcpw_ro_cfg($f);
}

function mcpw_fields() {
	$out = array();
	if (!isset($GLOBALS['fields']) || !is_array($GLOBALS['fields'])) return $out;
	foreach ($GLOBALS['fields'] as $i => $f) if (is_object($f) && $f->name !== '' && $f->name !== null) $out[$f->name] = $f;
	return $out;
}

function mcpw_keys() {
	$k = array();
	$n = isset($GLOBALS['numf']) ? (int)$GLOBALS['numf'] : 0;
	for ($i = 0; $i < max($n, 10); $i++) {
		if (isset($GLOBALS['idname'.$i]) && $GLOBALS['idname'.$i] !== '') $k[$i] = $GLOBALS['idname'.$i];
	}
	return $k;
}

/* Opciones de listas fijas, con el mismo separador que RAD_editfield(). */
function mcpw_static_options($f) {
	$extra = (string)$f->extra;
	if ($f->dtype === 'checkbox') {
		$a = explode(':', $extra);
		$off = ($a[0] === '' ? '0' : $a[0]); $on = (!isset($a[1]) || $a[1] === '' ? '1' : $a[1]);
		return array(array('value' => $off, 'label' => 'No'), array('value' => $on, 'label' => 'Sí'));
	}
	if ($extra === '') $extra = '0:No,1:Si';
	$sep = isset($GLOBALS['RAD_separatorValues']) && $GLOBALS['RAD_separatorValues'] !== '' ? $GLOBALS['RAD_separatorValues']
		: (count(explode("\n", $extra)) > 1 ? "\n" : (strpos($extra, '|') !== false ? '|' : ','));
	$o = array();
	foreach (explode($sep, $extra) as $it) {
		$it = trim($it, "\r");
		if ($it === '') continue;
		$kv = explode(':', $it, 2);
		$o[] = array('value' => $kv[0], 'label' => isset($kv[1]) ? $kv[1] : $kv[0]);
	}
	return $o;
}

function mcpw_display($f, $v) {
	if ($v === null || $v === '') return null;
	if (mcpw_is_list($f)) {
		$map = array();
		foreach (mcpw_static_options($f) as $o) $map[(string)$o['value']] = $o['label'];
		if (mcpw_is_multi($f)) {
			$l = array();
			foreach (explode(',', $v) as $x) if ($x !== '') $l[] = isset($map[$x]) ? $map[$x] : $x;
			return implode(', ', $l);
		}
		return isset($map[(string)$v]) ? $map[(string)$v] : null;
	}
	if (mcpw_is_dblist($f)) {
		$h = @RAD_showfield($f->dtype, $f->extra, $v);
		$t = trim(html_entity_decode(strip_tags((string)$h), ENT_QUOTES, 'UTF-8'));
		return $t !== '' && $t !== (string)$v ? $t : null;
	}
	if (preg_match('/^(dateint|datetimeint)/', $f->dtype) && ctype_digit((string)$v) && (int)$v > 0) {
		return $f->dtype === 'dateint' || $f->dtype === 'dateinttext' ? date('Y-m-d', (int)$v) : date('Y-m-d H:i:s', (int)$v);
	}
	return null;
}

function mcpw_format_row($row, $names) {
	$fields = mcpw_fields();
	$out = array();
	foreach ($names as $n) {
		if (!isset($fields[$n])) continue;
		$v = array_key_exists($n, $row) ? $row[$n] : null;
		$out[$n] = $v;
		if (mcpw_is_filefield($fields[$n]) && (string)$v !== '') { $out[$n.'__files'] = mcpw_file_names($v); continue; }
		$d = mcpw_display($fields[$n], $v);
		if ($d !== null) $out[$n.'__label'] = $d;
	}
	return $out;
}

/* ------------------------------------------------------- formulario web */

/* Pone en las globals (y en $_REQUEST/$_POST) el valor de un campo tal como lo
 * enviaría el formulario de RAD: fechas por componentes, checkbox, listas
 * múltiples como ",a,b,", números con RAD_str2num. */
function mcpw_set_form_value($f, $v, $strict = true) {
	$n = 'V0_'.$f->name;
	$set = function ($k, $val) { $GLOBALS[$k] = $val; $_REQUEST[$k] = $val; $_POST[$k] = $val; };
	if (is_bool($v)) $v = $v ? '1' : '0';
	if ($v === null) $v = '';
	$dt = $f->dtype;
	if (mcpw_is_multi($f)) {
		// El formulario envía cada opción marcada como ",clave," y RAD las concatena:
		// "a,b" o array(a,b) → ",a,,b," (igual que se guarda desde la web).
		$parts = array();
		$list = is_array($v) ? $v : explode(',', (string)$v);
		foreach ($list as $x) { $x = is_scalar($x) ? trim((string)$x) : ''; if ($x !== '') $parts[] = ','.$x.','; }
		$set($n, implode('', $parts));
		return;
	}
	if (is_array($v)) $v = implode(',', array_filter(array_map('strval', array_filter($v, 'is_scalar')), 'strlen'));
	$v = (string)$v;
	if ($dt === 'checkbox') {
		$a = explode(':', (string)$f->extra);
		$off = ($a[0] === '' ? '0' : $a[0]); $on = (!isset($a[1]) || $a[1] === '' ? '1' : $a[1]);
		$v = (in_array(strtolower($v), array('1', 'true', 'si', 'sí', 's', 'yes', 'on'), true) || $v === $on) ? $on : $off;
		$set($n, $v);
		return;
	}
	if (preg_match('/^(date|datetime|dateint|datetimeint|time|datetext|datetimetext|dateinttext|datetimeinttext)$/', $dt)) {
		$y = $m = $d = $h = $i = $s = '';
		if ($v !== '') {
			if (ctype_digit($v) && strlen($v) > 8 && strpos($dt, 'int') !== false) $v = date('Y-m-d H:i:s', (int)$v);
			if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?/', $v, $x)) {
				$y = $x[1]; $m = sprintf('%02d', $x[2]); $d = sprintf('%02d', $x[3]);
				if (isset($x[4])) { $h = sprintf('%02d', $x[4]); $i = sprintf('%02d', $x[5]); $s = sprintf('%02d', isset($x[6]) ? $x[6] : 0); }
			} elseif (preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/', $v, $x)) {
				$h = sprintf('%02d', $x[1]); $i = sprintf('%02d', $x[2]); $s = sprintf('%02d', isset($x[3]) ? $x[3] : 0);
			} else {
				if (!$strict) return;
				mcpw_fail('Formato de fecha no válido en '.$f->name.' (usa AAAA-MM-DD o AAAA-MM-DD HH:MM:SS).');
			}
			if ($y !== '' && !checkdate((int)$m, (int)$d, (int)$y) && $y !== '0000') {
				if (!$strict) return;
				mcpw_fail('Fecha no válida en '.$f->name.'.');
			}
		}
		if (strpos($dt, 'text') !== false) {
			$set($n.'_date', $y !== '' ? $d.$m.$y : '');
			$set($n.'_time', $h !== '' ? $h.$i.$s : '');
			$set($n, $y !== '' ? $d.$m.$y.($h !== '' ? ' '.$h.$i.$s : '') : '');
		} else {
			foreach (array('_year' => $y, '_month' => $m, '_day' => $d, '_hour' => $h, '_min' => $i, '_sec' => $s) as $suf => $val) $set($n.$suf, $val);
			$set($n, $v);
		}
		return;
	}
	if ((substr($f->type, 0, 3) === 'num' || substr($dt, 0, 3) === 'num') && $v !== '') {
		$v = RAD_str2num($v);
		if (!is_numeric($v)) { if (!$strict) return; mcpw_fail('Valor numérico no válido en '.$f->name.'.'); }
	}
	$set($n, $v);
}

function mcpw_check_value($name, $v) {
	if (is_array($v)) { foreach ($v as $x) mcpw_check_value($name, $x); return; }
	if ($v !== null && !is_scalar($v)) mcpw_fail('Valor no válido en '.$name.'.');
	if (is_string($v)) {
		if (!mcp_value_ok($v)) mcpw_fail('El valor de '.$name.' contiene caracteres no admitidos (barra invertida o de control).');
		if (strlen($v) > (int)mcp_cfg('max_value_length', 65535)) mcpw_fail('El valor de '.$name.' es demasiado largo.');
	}
}

/* Valor de lista: debe ser una de las opciones que ofrece el formulario
 * (lista fija del campo o fila de la tabla de la lista con su filtro). */
function mcpw_check_option($f, $v) {
	if ($f->dtype === 'checkbox' || $v === null || $v === '' || $v === array()) return;
	$items = array();
	if (mcpw_is_multi($f)) {
		foreach ((is_array($v) ? $v : explode(',', (string)$v)) as $x) { $x = trim((string)$x); if ($x !== '') $items[] = $x; }
	} else {
		if (is_bool($v)) return;
		$items[] = (string)$v;
	}
	if (!$items) return;
	if (mcpw_is_list($f)) {
		$ok = array();
		foreach (mcpw_static_options($f) as $o) $ok[(string)$o['value']] = true;
		foreach ($items as $x) if (!isset($ok[$x])) mcpw_fail('Valor no válido en '.$f->name.': '.$x.'. Usa list_values para ver las opciones.');
		return;
	}
	if (!mcpw_is_dblist($f)) return;
	list($pt, $pk, , $pfilter) = dbdecode($f);
	$pk = trim(explode(',', $pk)[0]);
	$ident = '/^[A-Za-z0-9_.]+$/';
	if (!preg_match($ident, $pt) || !preg_match($ident, $pk)) return;
	foreach ($items as $x) {
		$sql = 'SELECT 1 FROM '.$pt.' WHERE '.(trim((string)$pfilter) !== '' ? '('.$pfilter.') AND ' : '').$pk.'=? LIMIT 1';
		if (!mcp_one($sql, 's', array($x))) mcpw_fail('Valor no válido en '.$f->name.': '.$x.'. Usa list_values para ver las opciones.');
	}
}

/* --------------------------------------------------------------- claves */

/* Valida la clave y la deja en par<i> (y V0_par<i> en update), como el formulario. */
function mcpw_set_key($key, $update = false) {
	$S =& mcpw_state();
	$keys = mcpw_keys();
	if (!$keys) mcpw_fail('El módulo no define clave primaria.');
	if (!is_array($key)) {
		if (count($keys) !== 1) mcpw_fail('Este módulo tiene clave compuesta: pasa key como objeto {'.implode(', ', $keys).'}.');
		$key = array(reset($keys) => $key);
	}
	$vals = array();
	foreach ($keys as $i => $kname) {
		if (!array_key_exists($kname, $key)) mcpw_fail('Falta el campo de clave '.$kname.'.');
		$v = $key[$kname];
		if (!mcp_key_ok($v)) mcpw_fail('Valor de clave no válido en '.$kname.'.');
		$fx = isset($GLOBALS['RAD_findex']) && is_array($GLOBALS['RAD_findex']) ? $GLOBALS['RAD_findex'] : (isset($GLOBALS['findex']) ? $GLOBALS['findex'] : array()); // RAD 3: $RAD_findex
		$kf = isset($fx[$kname]) ? $GLOBALS['fields'][$fx[$kname]] : null;
		if ($kf && (preg_match('/^(auto_increment|num|int)/', (string)$kf->type) || preg_match('/^(auto_increment|num)/', (string)$kf->dtype))
			&& !preg_match('/^-?[0-9]+(\.[0-9]+)?$/', trim((string)$v))) mcpw_fail('Valor de clave no válido en '.$kname.' (debe ser un número).');
		$vals[$i] = (string)$v;
	}
	foreach ($key as $kname => $v) if (!in_array($kname, $keys, true)) mcpw_fail('Campo de clave desconocido: '.$kname.'.');
	$p = array();
	foreach ($vals as $i => $v) { $p['par'.$i] = $v; if ($update) $p['V0_par'.$i] = $v; }
	mcpw_inject($p, $update);
	$S['keys'] = array();
	foreach ($keys as $i => $kname) $S['keys'][$kname] = $vals[$i];
	return $S['keys'];
}

function mcpw_key_where() {
	$S =& mcpw_state();
	$db = mcp_db();
	$w = array();
	foreach ($S['keys'] as $k => $v) $w[] = $k."='".$db->real_escape_string($v)."'";
	return implode(' AND ', $w);
}

function mcpw_query_rows($sql) {
	$res = mcp_db()->query($sql);
	if (!$res) {
		error_log('RAD MCP worker SQL: '.mcp_db()->error);
		mcpw_fail('Error de base de datos al leer el módulo.');
	}
	$rows = array();
	while ($r = $res->fetch_assoc()) $rows[] = $r;
	return $rows;
}

function mcpw_read_record($with_filter = true) {
	$where = mcpw_key_where();
	$df = trim((string)$GLOBALS['defaultfilter']);
	if ($with_filter && $df !== '') $where = '('.$where.') AND ('.$df.')';
	$rows = mcpw_query_rows('SELECT * FROM '.$GLOBALS['tablename'].' WHERE '.$where);
	return $rows ? $rows[0] : null;
}

/* ------------------------------------------------------------- permisos */

function mcpw_menu_flags() {
	$g = function ($n) { return !empty($GLOBALS[$n]); };
	return array(
		'browse' => $g('menubrowse'), 'search' => $g('menusearch') || $g('menuminisearch'),
		'detail' => $g('menudetail'), 'new' => $g('menunew'), 'edit' => $g('menuedit'),
		'delete' => $g('menudelete'), 'print' => $g('menuprint'), 'report' => $g('menureport'),
	);
}

/* ------------------------------------------------------------- ganchos */

function mcpw_hook($stage) {
	$S =& mcpw_state();
	if ($S['done']) exit;
	switch ($stage) {
		case 'after_common': mcpw_after_common(); return false;
		case 'after_sql': return mcpw_after_sql();
		case 'after_rows': mcpw_after_rows(); return false;
		case 'before_delete': if ($S['action'] === 'delete') mcpw_before_write(); return false;
		case 'before_update': if (mcpw_is_update($S['action'])) mcpw_before_write(); return false;
		case 'before_insert': return false;
		case 'theme': return false;   // normalRAD.php real (RAD 3: antes de RAD_sql)
		case 'after_delete': if ($S['action'] === 'delete') mcpw_collect_write(array(), false); return false;
		case 'after_update': if (mcpw_is_update($S['action'])) mcpw_collect_write(array(), false); return false;
		case 'after_insert': if ($S['action'] === 'create') mcpw_collect_write(array(), false); return false;
		case 'render':
		default:
			if (in_array($S['action'], array('create', 'update', 'delete', 'putfile', 'rmfile'), true)) mcpw_collect_write(array(), false);
			mcpw_fail('El módulo no siguió el flujo esperado del motor CRUD de RAD.');
	}
	return false;
}

function mcpw_after_common() {
	$S =& mcpw_state();
	$a = $S['action'];
	$args = $S['args'];
	$fields = mcpw_fields();
	$menu = mcpw_menu_flags();
	if (!$fields) mcpw_fail('El módulo no define campos.');

	if ($a === 'describe') mcpw_finish(mcpw_describe($fields, $menu));
	if ($a === 'list_values') mcpw_finish(mcpw_list_values($fields, $args));

	if ($a === 'search' || $a === 'export') {
		if (!$menu['browse'] && !$menu['search']) mcpw_fail('Este usuario no puede listar ni buscar en el módulo.');
		if ($a === 'export' && !$menu['print'] && !$menu['report']) mcpw_fail('Este usuario no puede imprimir ni exportar el módulo.');
		if (!empty($S['link']) && !isset($fields[$S['link']])) mcpw_fail('Campo de enlace desconocido en el sub-listado.');
		mcpw_prepare_search($fields, $args);
		$GLOBALS['func'] = 'search';
		return;
	}
	if ($a === 'get' || $a === 'file') {
		if (!$menu['detail'] && !$menu['edit'] && !$menu['browse'] && !$menu['print']) mcpw_fail('Este usuario no puede ver fichas de este módulo.');
		if ($a === 'file') mcpw_file_check_field($fields, $args);
		mcpw_set_key(isset($args['key']) ? $args['key'] : null);
		$GLOBALS['func'] = 'detail';
		return;
	}
	if ($a === 'create') {
		if (!$menu['new']) mcpw_fail('Este usuario no puede crear registros en este módulo.');
		// RAD_insert cifra los campos md5/crypt/base64 con lo que llegue: sin poder
		// enviar la clave quedaría la de una cadena vacía. Esas altas, en la web.
		foreach ($fields as $f) if (mcpw_is_column($f) && mcpw_is_secret($f) && !$f->nonew && !$f->noinsert)
			mcpw_fail('Este módulo guarda credenciales: las altas se hacen en la web de RAD.');
		$vals = isset($args['values']) && is_array($args['values']) ? $args['values'] : array();
		foreach ($vals as $k => $v) {
			if (!isset($fields[$k])) mcpw_fail('Campo desconocido: '.$k.'.');
			if (!mcpw_can_create($fields[$k])) mcpw_fail('El campo '.$k.' no se puede rellenar al crear.');
			if (is_array($v) && !mcpw_is_multi($fields[$k])) mcpw_fail('El campo '.$k.' no admite varios valores.');
			mcpw_check_value($k, $v);
			mcpw_check_option($fields[$k], $v);
		}
		foreach ($fields as $n => $f) {
			if (!mcpw_can_create($f)) continue;
			if (array_key_exists($n, $vals)) { mcpw_set_form_value($f, $vals[$n]); continue; }
			// Valor por defecto que pondría el formulario "Nuevo" de RAD.
			if ((string)$f->vdefault !== '') {
				$dv = @evalVar($f->vdefault);
				if ((string)$dv !== '') mcpw_set_form_value($f, $dv, false);
			}
		}
		$GLOBALS['func'] = 'insert';
		return;
	}
	if ($a === 'update') {
		if (!$menu['edit']) mcpw_fail('Este usuario no puede modificar registros en este módulo.');
		$vals = isset($args['values']) && is_array($args['values']) ? $args['values'] : array();
		if (!$vals) mcpw_fail('No hay valores que modificar.');
		foreach ($vals as $k => $v) {
			if (!isset($fields[$k])) mcpw_fail('Campo desconocido: '.$k.'.');
			if (!mcpw_can_update($fields[$k])) mcpw_fail('El campo '.$k.' no se puede modificar.');
			if (is_array($v) && !mcpw_is_multi($fields[$k])) mcpw_fail('El campo '.$k.' no admite varios valores.');
			mcpw_check_value($k, $v);
			mcpw_check_option($fields[$k], $v);
		}
		mcpw_set_key(isset($args['key']) ? $args['key'] : null, true);
		$GLOBALS['func'] = 'update';
		return;
	}
	if ($a === 'putfile' || $a === 'rmfile') {
		if (!$menu['edit']) mcpw_fail('Este usuario no puede modificar registros en este módulo.');
		mcpw_file_check_field($fields, $args);
		$f = $fields[(string)$args['field']];
		if ($f->readonly || $f->noedit || $f->noupdate || mcpw_ro_cfg($f)) mcpw_fail('El campo '.$f->name.' no se puede modificar.');
		mcpw_set_key(isset($args['key']) ? $args['key'] : null, true);
		$GLOBALS['func'] = 'update';
		return;
	}
	if ($a === 'delete') {
		if (!$menu['delete']) mcpw_fail('Este usuario no puede borrar registros en este módulo.');
		mcpw_set_key(isset($args['key']) ? $args['key'] : null);
		$GLOBALS['func'] = 'delete';
		return;
	}
	mcpw_fail('Acción no soportada.');
}

/* Filtros → searchfield<i>/operator<i>/searchvalue<i> que procesa RAD_sql.php. */
function mcpw_prepare_search($fields, $args) {
	$ops = array('=' => '=', '!=' => '!=', '>' => '>', '>=' => '>=', '<' => '<', '<=' => '<=',
		'LIKE' => 'LIKE', 'NOT LIKE' => 'NOT LIKE', 'BEGIN' => 'BEGIN', 'BETWEEN' => 'BETWEEN',
		'IS NULL' => 'IS NULL', 'IS NOT NULL' => 'IS NOT NULL',
		'eq' => '=', 'ne' => '!=', 'gt' => '>', 'ge' => '>=', 'lt' => '<', 'le' => '<=',
		'contains' => 'LIKE', 'not_contains' => 'NOT LIKE', 'starts_with' => 'BEGIN', 'between' => 'BETWEEN',
		'is_empty' => 'IS NULL', 'not_empty' => 'IS NOT NULL');
	$filters = isset($args['filters']) && is_array($args['filters']) ? array_values($args['filters']) : array();
	if (count($filters) > 20) mcpw_fail('Demasiados filtros (máximo 20).');
	$p = array();
	foreach ($filters as $i => $flt) {
		if (!is_array($flt) || !isset($flt['field'])) mcpw_fail('Filtro no válido.');
		$n = (string)$flt['field'];
		if (!isset($fields[$n]) || mcpw_hidden($fields[$n]) || !mcpw_is_column($fields[$n]))
			mcpw_fail('Campo de filtro desconocido: '.$n.'.');
		if (!$fields[$n]->searchable && !in_array($n, mcpw_keys(), true))
			mcpw_fail('El campo '.$n.' no es buscable en este módulo.');
		$opk = isset($flt['op']) ? (string)$flt['op'] : '=';
		$opk2 = strtoupper($opk);
		if (isset($ops[$opk])) $op = $ops[$opk]; elseif (isset($ops[$opk2])) $op = $ops[$opk2]; else mcpw_fail('Operador no válido: '.$opk.'.');
		$v = isset($flt['value']) ? $flt['value'] : '';
		$v2 = isset($flt['value_to']) ? $flt['value_to'] : '';
		if (is_bool($v)) $v = $v ? '1' : '0';
		if (!is_scalar($v) || !is_scalar($v2)) mcpw_fail('Valor de filtro no válido en '.$n.'.');
		$v = (string)$v; $v2 = (string)$v2;
		foreach (array($v, $v2) as $x) {
			if (!mcp_value_ok($x) || strlen($x) > 500) mcpw_fail('Valor de filtro no válido en '.$n.'.');
			// RAD_sql.php no escapa la comilla en estos casos (R5): se rechazan.
			if (strpos($x, "','") !== false || (strlen($x) > 1 && $x[0] === "'" && substr($x, -1) === "'")) mcpw_fail('Valor de filtro no válido en '.$n.'.');
			if (mcpw_is_multi($fields[$n]) && strpos($x, "'") !== false) mcpw_fail('Valor de filtro no válido en '.$n.'.');
		}
		// RAD_sql.php mete searchvalueTO en el SQL sin escapar (<='...'): fallo del
		// núcleo. Aquí no se admite ninguna comilla en value_to, y solo se usa en BETWEEN.
		if ($op !== 'BETWEEN') $v2 = '';
		if (strpos($v2, "'") !== false) mcpw_fail('Valor de filtro no válido en '.$n.' (value_to no admite comillas).');
		if ($op === 'BETWEEN' && $v === '' && $v2 === '') mcpw_fail('BETWEEN necesita value o value_to en '.$n.'.');
		$p['searchfield'.$i] = $n;
		$p['operator'.$i] = $op;
		$p['searchvalue'.$i] = $v;
		$p['searchvalueTO'.$i] = $v2;
	}
	$match = isset($args['match']) ? strtolower((string)$args['match']) : 'all';
	if (!in_array($match, array('all', 'any'), true)) mcpw_fail('match debe ser all o any.');
	$p['MaxSearchFields'] = (string)max(1, count($filters));
	if ($filters) $p['RAD_methodSearch'] = $match === 'any' ? 'OR' : 'AND';
	if (!$filters) { $p['searchfield0'] = ''; $p['operator0'] = ''; $p['searchvalue0'] = ''; }
	mcpw_inject($p, false);

	// Orden: solo campos marcados como ordenables.
	$S =& mcpw_state();
	$S['order'] = null;
	if (isset($args['order_by']) && $args['order_by'] !== '') {
		$o = (string)$args['order_by'];
		if (!isset($fields[$o]) || mcpw_hidden($fields[$o]) || !mcpw_is_column($fields[$o]) || $fields[$o]->orderby === false)
			mcpw_fail('No se puede ordenar por '.$o.'.');
		$S['order'] = $o;
	}
	// Columnas devueltas.
	$cols = array();
	if (isset($args['fields']) && is_array($args['fields']) && $args['fields']) {
		foreach ($args['fields'] as $n) {
			$n = (string)$n;
			if (!isset($fields[$n]) || !mcpw_visible($fields[$n])) mcpw_fail('Campo no disponible: '.$n.'.');
			$cols[] = $n;
		}
	} else {
		foreach ($fields as $n => $f) if ($f->browsable && !mcpw_hidden($f) && mcpw_is_column($f)) $cols[] = $n;
	}
	foreach (array_reverse(mcpw_keys()) as $k) if (!in_array($k, $cols, true) && isset($fields[$k]) && !mcpw_hidden($fields[$k])) array_unshift($cols, $k);
	$S['cols'] = $cols;
}

/* Tras el primer RAD_sql.php: leer filas (search/export/get). */
function mcpw_after_sql() {
	$S =& mcpw_state();
	if ($S['sql_done']) return false;
	$S['sql_done'] = true;
	$a = $S['action'];
	if ($a === 'search' || $a === 'export') {
		if ($GLOBALS['func'] === 'error') mcpw_fail('RAD no pudo aplicar los filtros.');
		$found = (int)$GLOBALS['found'];
		$max = $a === 'export' ? (int)mcp_cfg('export_max_rows', 5000) : (int)mcp_cfg('max_rows', 200);
		$limit = isset($S['args']['limit']) ? (int)$S['args']['limit'] : ($a === 'export' ? $max : (int)mcp_cfg('default_rows', 25));
		$limit = max(1, min($max, $limit));
		$offset = max(0, (int)(isset($S['args']['offset']) ? $S['args']['offset'] : 0));
		$sql = 'SELECT * FROM '.$GLOBALS['tablename'];
		$df = trim((string)$GLOBALS['defaultfilter']);
		if ($df !== '') $sql .= ' WHERE '.$df;
		if (!empty($GLOBALS['RAD_groupby'])) $sql .= ' GROUP BY '.$GLOBALS['RAD_groupby'];
		$desc = !empty($S['args']['desc']);
		if ($S['order'] !== null) {
			$sql .= ' ORDER BY '.$GLOBALS['tablename'].'.'.$S['order'].($desc ? ' DESC' : '');
		} elseif (!empty($GLOBALS['RAD_orderby'])) {
			$sql .= ' ORDER BY '.$GLOBALS['RAD_orderby'];
		} elseif (!empty($GLOBALS['orderby']) && preg_match('/^[A-Za-z0-9_.]+( (ASC|DESC))?$/i', trim($GLOBALS['orderby']))) {
			$sql .= ' ORDER BY '.trim($GLOBALS['orderby']).(!empty($GLOBALS['desc']) ? ' DESC' : '');
		}
		$sql .= ' LIMIT '.$offset.','.$limit;
		$S['rows'] = mcpw_query_rows($sql);
		$S['found'] = $found; $S['offset'] = $offset; $S['limit'] = $limit;
		return true;
	}
	if ($a === 'get' || $a === 'file') {
		$row = mcpw_read_record(true);
		if (!$row) mcpw_fail('Registro no encontrado o no visible para este usuario.');
		$S['rows'] = array($row);
		return true;
	}
	return false;
}

/* Tras pasar cada fila por los hooks .defaults.php (como RAD_browse/RAD_edit). */
function mcpw_after_rows() {
	$S =& mcpw_state();
	$fields = mcpw_fields();
	if ($S['action'] === 'file') mcpw_finish(mcpw_file_pick($fields, $S['rows'][0], $S['args']));
	if ($S['action'] === 'get') {
		$row = $S['rows'][0];
		$names = array();
		foreach ($fields as $n => $f) if (mcpw_visible($f)) $names[] = $n;
		foreach (mcpw_keys() as $k) if (!in_array($k, $names, true) && isset($fields[$k]) && !mcpw_hidden($fields[$k])) array_unshift($names, $k);
		mcpw_finish(array('key' => $S['keys'], 'record' => mcpw_format_row($row, $names), 'subrecords' => mcpw_subrecords($fields, $row)));
	}
	$rows = array();
	foreach ($S['rows'] as $r) $rows[] = mcpw_format_row($r, $S['cols']);
	mcpw_finish(array('total' => $S['found'], 'offset' => $S['offset'], 'limit' => $S['limit'],
		'returned' => count($rows), 'columns' => $S['cols'], 'rows' => $rows));
}

/* Ficheros .defaults.php que RAD_browse incluye por fila. */
function mcpw_defaults_files() {
	$d = $GLOBALS['V_dir']; $m = $GLOBALS['V_mod'];
	$fn = isset($GLOBALS['filename']) ? (string)$GLOBALS['filename'] : '';
	$l = array();
	$c = "modules/$d/common.defaults.php"; if (is_file($c)) $l[] = $c;
	$c = $fn !== '' ? "modules/$d/$fn.defaults.php" : "modules/$d/$m.defaults.php"; if (is_file($c)) $l[] = $c;
	foreach (array(defined('_DEF_appname') ? _DEF_appname : '', defined('_DEF_appinstance') ? _DEF_appinstance : '') as $app) {
		if ($app === '') continue;
		$c = "modules/$d/$m.$app.defaults.php"; if (is_file($c)) $l[] = $c;
	}
	return $l;
}

/* Sub-listados (campos RAD_subbrowse.php): módulo hijo y campo de enlace. */
function mcpw_subrecords($fields, $row) {
	$subs = array();
	foreach ($fields as $n => $f) {
		if (!mcpw_is_sub($f) || $f->nodetail || mcp_field_blocked(mcpw_table(), $n)) continue;
		$dir = $GLOBALS['V_dir']; $file = $f->name; $idmod = null;
		$a = explode('/', $file); if (count($a) > 1) { $dir = $a[0]; $file = $a[1]; }
		$b = explode(':', $file); if (count($b) > 1) { $idmod = (int)$b[0]; $file = $b[1]; }
		$link = explode(':', (string)$f->vdefault);
		$pf = explode(',', $link[0]); $cf = explode(',', isset($link[1]) ? $link[1] : $link[0]);
		$pfield = $pf[0]; $cfield = $cf[0];
		if (!$idmod) {
			$r = mcp_one('SELECT idmodulo FROM `'.mcp_const_mod('_DBT_MODULES', 'modulos').'` WHERE directorio=? AND fichero=? ORDER BY orden LIMIT 1', 'ss', array($dir, $file));
			$idmod = $r ? (int)$r['idmodulo'] : null;
		}
		$subs[] = array('field' => $n, 'title' => (string)$f->title, 'module' => $dir.'/'.$file, 'idmod' => $idmod,
			'child_field' => $cfield, 'parent_field' => $pfield,
			'value' => array_key_exists($pfield, $row) ? $row[$pfield] : null,
			'blocked' => mcp_module_blocked($dir, $file));
	}
	return $subs;
}

/* -------------------------------------------------------- describe/listas */

function mcpw_describe($fields, $menu) {
	$S =& mcpw_state();
	$keys = mcpw_keys();
	$out = array();
	foreach ($fields as $n => $f) {
		if (mcpw_hidden($f) || mcpw_is_sub($f) || $f->type === 'function') continue;
		$d = array('name' => $n, 'title' => (string)$f->title, 'type' => (string)$f->type, 'dtype' => (string)$f->dtype,
			'length' => (string)$f->length,
			'required' => !$f->canbenull && $f->dtype !== 'checkbox' && $f->dtype !== 'auto_increment',
			'key' => in_array($n, $keys, true),
			'can_create' => mcpw_can_create($f), 'can_update' => mcpw_can_update($f),
			'in_list' => (bool)$f->browsable, 'in_detail' => !$f->nodetail, 'searchable' => (bool)$f->searchable,
			'sortable' => $f->orderby !== false);
		if ((string)$f->help !== '') $d['help'] = (string)$f->help;
		$vd = (string)$f->vdefault;
		if ($vd !== '') $d['default'] = ($vd[0] === "'" || $vd[0] === '`' || strpos($vd, '$') !== false) ? '(calculado por RAD)' : $vd;
		if (mcpw_is_multi($f)) $d['multiple'] = true;
		if (mcpw_is_list($f)) { $o = mcpw_static_options($f); $d['options'] = array_slice($o, 0, 200); }
		if (mcpw_is_dblist($f)) $d['options_from'] = 'list_values';
		if (preg_match('/date|time/', $f->dtype)) $d['format'] = strpos($f->dtype, 'time') !== false && strpos($f->dtype, 'date') !== false
			? 'AAAA-MM-DD HH:MM:SS' : (strpos($f->dtype, 'date') !== false ? 'AAAA-MM-DD' : 'HH:MM:SS');
		if (mcpw_is_filefield($f)) $d['note'] = 'Fichero: se lee con get_file y se sube o quita con put_file/remove_file';
		$out[] = $d;
	}
	$subs = array();
	foreach ($fields as $n => $f) {
		if (!mcpw_is_sub($f) || $f->nodetail) continue;
		$s = mcpw_subrecords(array($n => $f), array());
		$subs[] = array('field' => $n, 'title' => (string)$f->title, 'module' => $s[0]['module'], 'idmod' => $s[0]['idmod'],
			'child_field' => $s[0]['child_field'], 'parent_field' => $s[0]['parent_field']);
	}
	return array(
		'module' => array('idmod' => $S['mod']['idmod'], 'module' => $S['mod']['dir'].'/'.$S['mod']['file'],
			'title' => (string)(isset($GLOBALS['title']) && $GLOBALS['title'] !== '' ? $GLOBALS['title'] : $S['mod']['title']),
			'table' => mcpw_table()),
		'key' => array_values($keys),
		'actions' => array('search' => $menu['browse'] || $menu['search'], 'get' => $menu['detail'] || $menu['edit'] || $menu['browse'] || $menu['print'],
			'create' => $menu['new'], 'update' => $menu['edit'], 'delete' => $menu['delete'], 'export' => ($menu['browse'] || $menu['search']) && ($menu['print'] || $menu['report'])),
		'fields' => $out,
		'subrecords' => $subs,
		'filter_operators' => array('=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'BEGIN', 'BETWEEN', 'IS NULL', 'IS NOT NULL'),
	);
}

function mcpw_list_values($fields, $args) {
	$n = isset($args['field']) ? (string)$args['field'] : '';
	if (!isset($fields[$n]) || mcpw_hidden($fields[$n])) mcpw_fail('Campo desconocido: '.$n.'.');
	$f = $fields[$n];
	$q = isset($args['query']) ? (string)$args['query'] : '';
	if (!mcp_value_ok($q) || strlen($q) > 100) mcpw_fail('Texto de búsqueda no válido.');
	$limit = max(1, min(200, isset($args['limit']) ? (int)$args['limit'] : 50));
	if (mcpw_is_list($f)) {
		$o = mcpw_static_options($f);
		if ($q !== '') $o = array_values(array_filter($o, function ($x) use ($q) {
			return stripos($x['label'], $q) !== false || stripos($x['value'], $q) !== false; }));
		return array('field' => $n, 'values' => array_slice($o, 0, $limit), 'truncated' => count($o) > $limit);
	}
	if (!mcpw_is_dblist($f)) mcpw_fail('El campo '.$n.' no tiene lista de valores.');
	list($pt, $pk, $ptitle, $pfilter, $pparent, $porder) = dbdecode($f);
	$pk = trim(explode(',', $pk)[0]);
	$ident = '/^[A-Za-z0-9_.]+$/';
	if (!preg_match($ident, $pt) || !preg_match($ident, $pk)) mcpw_fail('Lista de valores no soportada para '.$n.'.');
	$titles = array();
	foreach (explode(',', (string)$ptitle) as $t) { $t = trim($t); if ($t !== '' && preg_match($ident, $t)) $titles[] = $t; }
	if (!$titles) $titles = array($pk);
	$where = array(); $types = ''; $params = array();
	if (trim((string)$pfilter) !== '') $where[] = '('.$pfilter.')';
	if ($q !== '') {
		$like = '%'.addcslashes($q, '%_').'%';
		$or = array();
		foreach (array_merge(array($pk), $titles) as $t) { $or[] = $t.' LIKE ?'; $types .= 's'; $params[] = $like; }
		$where[] = '('.implode(' OR ', $or).')';
	}
	$order = (trim((string)$porder) !== '' && preg_match($ident, trim($porder))) ? trim($porder) : $titles[0];
	$sql = 'SELECT * FROM '.$pt.($where ? ' WHERE '.implode(' AND ', $where) : '').' ORDER BY '.$order.' LIMIT '.($limit + 1);
	$rows = mcp_all($sql, $types, $params);
	$vals = array();
	foreach ($rows as $r) {
		$lab = array();
		foreach ($titles as $t) if (isset($r[$t]) && $r[$t] !== '') $lab[] = $r[$t];
		$vals[] = array('value' => isset($r[$pk]) ? $r[$pk] : null, 'label' => implode(' ', $lab));
	}
	return array('field' => $n, 'values' => array_slice($vals, 0, $limit), 'truncated' => count($vals) > $limit);
}

/* --------------------------------------------------------- escrituras */

/* Antes de RAD_update/RAD_delete: el registro debe ser visible con el
 * defaultfilter del módulo (RAD_delete no lo comprueba por sí mismo). En update
 * se completan los campos editables con su valor actual, como el formulario. */
function mcpw_before_write() {
	$S =& mcpw_state();
	$row = mcpw_read_record(true);
	if (!$row) mcpw_fail('Registro no encontrado o no visible para este usuario.');
	$S['before'] = $row;
	if (mcpw_is_update($S['action'])) {
		$vals = $S['action'] === 'update' ? $S['args']['values'] : array();
		$filevals = $S['action'] === 'update' ? array() : mcpw_file_prepare_write($row, $S['args']);
		// Como el formulario de edición de RAD: se reenvían TODAS las columnas con su
		// valor actual salvo las que se cambian. Así RAD_update no vacía campos que la
		// web conserva (noedit, readonly_fields...) ni re-cifra las claves md5/crypt/base64
		// (RAD_update las cifra si el valor enviado difiere del de la base de datos).
		foreach (mcpw_fields() as $n => $f) {
			if (!mcpw_is_column($f) || $f->name === '' || $f->dtype === 'auto_increment' || $f->type === 'auto_increment') continue;
			if (mcpw_is_filefield($f)) {
				// "Dejar" el contenido: RAD escribe en el campo lo que llega en V_A_V0_<campo>, que en la web es el valor
				// actual (campo oculto del formulario). Sin él, un cambio de cualquier otro campo vaciaba los ficheros.
				$cur = array_key_exists($n, $filevals) ? $filevals[$n] : (array_key_exists($n, $row) && $row[$n] !== null ? (string)$row[$n] : '');
				mcpw_inject(array('V_ACT_V0_'.$n => 'leave', 'V_A_V0_'.$n => $cur, 'V0_'.$n => $cur), true);
				continue;
			}
			if (mcpw_can_update($f) && array_key_exists($n, $vals)) { mcpw_set_form_value($f, $vals[$n]); continue; }
			if (!array_key_exists($n, $row)) continue;
			if (mcpw_is_secret($f) || mcpw_hidden($f)) {
				$raw = $row[$n] === null ? '' : (string)$row[$n];
				mcpw_inject(array('V0_'.$n => $raw), true);
				continue;
			}
			mcpw_set_form_value($f, $row[$n], false);
		}
	}
}

function mcpw_collect_write($msgs, $from_shutdown) {
	$S =& mcpw_state();
	if ($S['done']) return;
	$err = (string)(isset($GLOBALS['RAD_errorstr']) ? $GLOBALS['RAD_errorstr'] : '');
	$a = $S['action'];
	$msg = function ($def) use ($err, $msgs) {
		$m = mcp_safe_msg($err);
		if ($m === '' && $msgs) $m = implode(' ', $msgs);
		return $m !== '' ? $m : $def;
	};
	$S['done'] = true;
	if ($a === 'delete') {
		if (!$S['keys']) { $S['ok'] = false; $S['error'] = $msg('RAD no borró el registro.'); return; }
		$still = mcpw_read_record(false);
		if ($still) { $S['ok'] = false; $S['error'] = $msg('RAD no borró el registro.'); }
		else { $S['ok'] = true; $S['result'] = array('deleted' => true, 'key' => $S['keys']); }
	} elseif (mcpw_is_update($a)) {
		$okc = defined('_DEF_NLSRecordUpdated') ? _DEF_NLSRecordUpdated : '_DEF_NLSRecordUpdated';
		if (strpos($err, $okc) !== false && $GLOBALS['func'] !== 'error') {
			$S['ok'] = true;
			$r = $S['keys'] ? mcpw_read_record(false) : null;
			$S['result'] = array('updated' => true, 'key' => $S['keys'], 'record' => $r ? mcpw_visible_record($r) : null);
			if ($a !== 'update') $S['result'] = array_merge($S['result'], mcpw_file_after_write($r));
		} else {
			$S['ok'] = false; $S['error'] = $msg('RAD no confirmó la modificación.');
			if (!empty($S['put_written']) && is_file($S['put_written'])) @unlink($S['put_written']);   // el registro no cambió: fuera el fichero
		}
	} elseif ($a === 'create') {
		$okc = defined('_DEF_NLSRecordInserted') ? _DEF_NLSRecordInserted : '_DEF_NLSRecordInserted';
		if (strpos($err, $okc) !== false && $GLOBALS['func'] !== 'error') {
			$S['ok'] = true;
			$key = array();
			foreach (mcpw_keys() as $i => $k) {
				$v = isset($GLOBALS['par'.$i]) ? $GLOBALS['par'.$i] : '';
				if ($v === '' && isset($GLOBALS['V0_'.$k])) $v = $GLOBALS['V0_'.$k];
				$key[$k] = $v;
			}
			$rec = null;
			if ($key && !in_array('', $key, true) && array_reduce($key, function ($c, $v) { return $c && mcp_key_ok($v); }, true)) {
				$S['keys'] = $key;
				$r = mcpw_read_record(false);
				$rec = $r ? mcpw_visible_record($r) : null;
			}
			$S['result'] = array('created' => true, 'key' => $key, 'record' => $rec);
		} else { $S['ok'] = false; $S['error'] = $msg('RAD no creó el registro.'); }
	}
	if (!$from_shutdown) exit;
}

function mcpw_visible_record($row) {
	$names = array();
	foreach (mcpw_fields() as $n => $f) if (mcpw_visible($f)) $names[] = $n;
	return mcpw_format_row($row, $names);
}

/* ------------------------------------------------------------- ficheros */

/* Entradas de un campo file/image: una ruta por línea, relativa a files/<bd>/. */
function mcpw_file_entries($v) {
	$out = array();
	foreach (preg_split('/[\r\n]+/', (string)$v) as $e) { $e = trim($e); if ($e !== '') $out[] = $e; }
	return $out;
}

/* Nombre original: RAD guarda "AAAA-M/D-H-M-S.usuario.nombre" (o "AAAA-M-D-H-M-S.nombre" en versiones viejas). */
function mcpw_file_display($e) {
	$b = basename($e);
	if (preg_match('#^\d{4}-\d{1,2}/\d{1,2}-\d{1,2}-\d{1,2}-\d{1,2}\.[^./]*\.(.+)$#', $e, $m)) return $m[1];
	if (preg_match('#^\d{4}-\d{1,2}-\d{1,2}-\d{1,2}-\d{1,2}-\d{1,2}\.(.+)$#', $b, $m)) return $m[1];
	return $b;
}

function mcpw_file_names($v) {
	$out = array();
	foreach (mcpw_file_entries($v) as $i => $e) $out[] = array('file' => $i + 1, 'name' => mcpw_file_display($e));
	return $out;
}

/* Antes de leer el registro: el campo tiene que ser un fichero visible en la ficha. */
function mcpw_file_check_field($fields, $args) {
	$n = isset($args['field']) ? (string)$args['field'] : '';
	if ($n === '' || !isset($fields[$n])) mcpw_fail('Campo desconocido: '.$n.'.');
	$f = $fields[$n];
	if (!mcpw_is_filefield($f)) mcpw_fail('El campo '.$n.' no es un fichero.');
	if (!mcpw_visible($f) || mcp_field_blocked(mcpw_table(), $n) || mcpw_is_secret($f)) mcpw_fail('Campo no disponible por MCP.');
}

/* Elige el fichero del registro (nunca una ruta del cliente) y comprueba que está dentro de files/<bd>/. */
function mcpw_file_pick($fields, $row, $args) {
	$n = (string)$args['field'];
	$entries = mcpw_file_entries(isset($row[$n]) ? $row[$n] : '');
	if (!$entries) mcpw_fail('El campo '.$n.' no tiene ningún fichero en este registro.');
	$want = isset($args['file']) ? $args['file'] : null;
	$idx = null;
	if ($want === null || $want === '') {
		if (count($entries) > 1) mcpw_fail('El campo tiene '.count($entries).' ficheros: indica cuál con file (1 a '.count($entries).').');
		$idx = 0;
	} elseif (is_int($want) || ctype_digit((string)$want)) {
		$idx = (int)$want - 1;
		if ($idx < 0 || $idx >= count($entries)) mcpw_fail('No existe el fichero '.$want.' (hay '.count($entries).').');
	} else {
		foreach ($entries as $i => $e) if ($e === (string)$want || mcpw_file_display($e) === (string)$want) { $idx = $i; break; }
		if ($idx === null) mcpw_fail('No hay ningún fichero con ese nombre en el campo.');
	}
	$e = $entries[$idx];
	$dbs = array();
	if (!empty($GLOBALS['dbname'])) $dbs[] = (string)$GLOBALS['dbname'];
	if (defined('_DEF_dbname')) $dbs[] = (string)_DEF_dbname;
	if (defined('_DEF_dbnameold')) $dbs[] = (string)_DEF_dbnameold;
	$path = null;
	foreach (array_unique($dbs) as $db) {
		if ($db === '' || !preg_match('/^[A-Za-z0-9_.-]+$/', $db) || $db[0] === '.') continue;
		$base = realpath(MCP_DOCROOT.'/files/'.$db);
		if ($base === false) continue;
		$p = realpath($base.'/'.$e);
		if ($p !== false && strpos($p, $base.DIRECTORY_SEPARATOR) === 0 && is_file($p) && is_readable($p)) { $path = $p; break; }
	}
	if ($path === null) mcpw_fail('El fichero no está en el servidor.');
	return array('path' => $path, 'name' => mcpw_file_display($e), 'stored' => $e, 'size' => filesize($path),
		'field' => $n, 'file' => $idx + 1, 'files' => count($entries), 'image_field' => (bool)preg_match('/^(image|img|imagen|foto)/i', $fields[$n]->dtype));
}

function mcpw_is_update($a) { return $a === 'update' || $a === 'putfile' || $a === 'rmfile'; }

/* Nombre seguro para guardar en files/ (Apache lo sirve tal cual en algunas instalaciones): como RAD_nameSecure
 * de RAD 3, también en RAD 2, cuya versión solo cubría .php/.pl/.inc. */
function mcpw_file_safe_name($n) {
	$n = trim(str_replace(array('/', '\\', "\0"), '', (string)$n));
	$n = preg_replace('/[\x00-\x1f\x7f]+/', '', $n);
	$n = preg_replace('/\s+/', '_', $n);
	if ($n === '' || $n === '.' || $n === '..') mcpw_fail('Nombre de fichero no válido.');
	$ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
	if ($ext !== 'txt' && (preg_match('/^(ph.*|pl|inc|cgi|py|sh|bash|asp|aspx|jsp|htm|html|xhtml|shtml|svg|svgz|js|mjs|htaccess|htpasswd|ini|phar|exe|bat|cmd|com|scr|vbs|jar)$/', $ext)
		|| $n[0] === '.' || preg_match('/\.(php\d*|phtml|phar|pht|cgi|pl|py|sh|html?|svg)\./i', $n))) $n .= '.txt';
	return function_exists('RAD_nameSecure') ? RAD_nameSecure($n) : $n;
}

/* Antes del UPDATE de put_file/remove_file: escribe el fichero nuevo como RAD (RAD_nameDownload: files/<bd>/AAAA-M/D-H-M-S.usuario.nombre)
 * y devuelve el valor nuevo del campo; RAD lo guarda con su UPDATE (hooks, log). */
function mcpw_file_prepare_write($row, $args) {
	$S =& mcpw_state();
	$n = (string)$args['field'];
	$f = mcpw_fields()[$n];
	$entries = mcpw_file_entries(isset($row[$n]) ? $row[$n] : '');
	$S['unlink_after'] = array();
	if ($S['action'] === 'rmfile') {
		if (!$entries) mcpw_fail('El campo '.$n.' no tiene ficheros.');
		$want = isset($args['file']) ? $args['file'] : null;
		$idx = null;
		if ($want === null || $want === '') { if (count($entries) > 1) mcpw_fail('El campo tiene '.count($entries).' ficheros: indica cuál con file.'); $idx = 0; }
		elseif (is_int($want) || ctype_digit((string)$want)) $idx = (int)$want - 1;
		else foreach ($entries as $i => $e) if ($e === (string)$want || mcpw_file_display($e) === (string)$want) { $idx = $i; break; }
		if ($idx === null || !isset($entries[$idx])) mcpw_fail('No existe ese fichero en el campo.');
		$S['unlink_after'][] = $entries[$idx];
		$S['file_name'] = mcpw_file_display($entries[$idx]);
		unset($entries[$idx]);
		return array($n => implode("\n", array_values($entries)));
	}
	$tmp = isset($args['tmp']) ? (string)$args['tmp'] : '';
	$rt = realpath($tmp); $td = realpath(sys_get_temp_dir());
	if ($rt === false || $td === false || dirname($rt) !== $td || strncmp(basename($rt), 'radmcp-up-', 10) !== 0 || !is_file($rt)) mcpw_fail('Fichero temporal no válido.');
	if (preg_match('/^(image|img|imagen|foto)/i', $f->dtype)) {
		$info = @getimagesize($rt);
		if (!$info || !in_array($info[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP), true)) mcpw_fail('El campo '.$n.' es de imagen: el fichero tiene que ser JPEG, PNG, GIF o WebP.');
	}
	$name = mcpw_file_safe_name(isset($args['name']) ? $args['name'] : '');
	$GLOBALS['RAD_filenameIduser'] = isset($GLOBALS['RAD_filenameIduser']) ? $GLOBALS['RAD_filenameIduser'] : '';
	list($dest, $stored) = RAD_nameDownload($name);
	// Dos ficheros en el mismo segundo con el mismo nombre: que no se pisen.
	for ($i = 2; file_exists($dest) && $i < 50; $i++) { list($dest, $stored) = RAD_nameDownload(pathinfo($name, PATHINFO_FILENAME).'-'.$i.(pathinfo($name, PATHINFO_EXTENSION) !== '' ? '.'.pathinfo($name, PATHINFO_EXTENSION) : '')); }
	$base = realpath(MCP_DOCROOT.'/files');
	$dd = realpath(dirname($dest));
	if ($base === false || $dd === false || strpos($dd.DIRECTORY_SEPARATOR, $base.DIRECTORY_SEPARATOR) !== 0 || file_exists($dest)) mcpw_fail('No se puede guardar el fichero en files/.');
	if (!@copy($rt, $dest)) mcpw_fail('No se ha podido escribir el fichero en el servidor (permisos de files/).');
	@chmod($dest, 0644);
	$S['put_written'] = realpath($dest) ?: $dest;   // absoluta: el borrado si falla puede ir en la función de cierre
	$S['file_name'] = mcpw_file_display($stored);
	if (!empty($args['mode']) && $args['mode'] === 'replace') { $S['unlink_after'] = $entries; $entries = array(); }
	$entries[] = $stored;
	return array($n => implode("\n", $entries));
}

/* Tras el UPDATE correcto: los ficheros quitados van a files/deleted/ (RAD_unlink), como en la web. */
function mcpw_file_after_write($r) {
	$S =& mcpw_state();
	// RAD_unlink usa rutas relativas (files/...) y esto puede correr en la función de cierre, donde Apache cambia el directorio.
	$cwd = getcwd(); @chdir(MCP_DOCROOT);
	foreach ((array)$S['unlink_after'] as $e) if (function_exists('RAD_unlink') && strpos($e, '..') === false) @RAD_unlink($e);
	if ($cwd !== false) @chdir($cwd);
	$n = (string)$S['args']['field'];
	return array('field' => $n, 'file_name' => isset($S['file_name']) ? $S['file_name'] : '',
		'files' => mcpw_file_names($r && isset($r[$n]) ? $r[$n] : ''));
}
