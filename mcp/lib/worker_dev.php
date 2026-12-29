<?php
/*
 * Ejecutor: acciones del generador por MCP.
 *
 *  dev_schema   tablas, perfiles, grupos de menú y módulos generados (o columnas de una tabla)
 *  dev_ddl      CREATE TABLE / ALTER TABLE ADD COLUMN desde una especificación estructurada
 *  gen_form     ejecuta phpGenRAD (genform) y devuelve su formulario GEN ya leído
 *  gen_write    ejecuta phpGenRAD (genmod) con ese formulario: escribe .php y .prj.php
 *  gen_restore  vuelve a poner una versión guardada en mcp_devhistory
 *
 * genform y genmod se ejecutan a través de modules.php con la fila de modulos del
 * Generador, así que RAD comprueba que el usuario puede abrirlo. Antes de cada
 * escritura se guarda la versión anterior de los dos ficheros.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }
require_once __DIR__.'/devcommon.php';
require_once __DIR__.'/worker_gen3.php';

function mcpw_dev_actions() { return array('dev_schema', 'dev_ddl', 'gen_form', 'gen_write', 'gen_restore'); }

/* opcache revalida los ficheros cada revalidate_freq segundos: tras escribir (o antes de
   leer) un .php/.prj.php hay que invalidarlo o el siguiente include ve la versión anterior. */
function mcpw_dev_uncache($paths) {
	clearstatcache();
	if (!function_exists('opcache_invalidate')) return;
	foreach ((array)$paths as $f) @opcache_invalidate($f, true);
}

function mcpw_dev_genrow() {
	$T = mcp_const_mod('_DBT_MODULES', 'modulos');
	return mcp_one("SELECT * FROM `$T` WHERE directorio='phpGenRAD' AND fichero='indexRAD' AND activo='1' ORDER BY idmodulo LIMIT 1");
}

/* Generador activado + RAD deja al usuario abrir phpGenRAD. */
function mcpw_dev_gate() {
	if (!mcp_cfg('dev_enabled')) mcpw_fail('El generador por MCP está desactivado en este RAD (dev_enabled).');
	$row = mcpw_dev_genrow();
	if (!$row) mcpw_fail('Este RAD no tiene el Generador (phpGenRAD/indexRAD) activo en la tabla modulos.');
	if (!is_admin() && !is_modulepermitted($row['idmodulo'], 'phpGenRAD', 'indexRAD'))
		mcpw_fail('RAD no permite a este usuario usar el Generador.');
	return $row;
}

/* CRUD de admin/modulos para dar de alta o cambiar la entrada de menú de un módulo generado. */
function mcpw_dev_menu_allowed($job, $action, $dir, $file) {
	if (empty($job['dev']) || $dir !== 'admin' || $file !== 'modulos') return false;
	if (!in_array($action, array('create', 'update', 'get'), true)) return false;
	mcpw_dev_gate();
	$args = isset($job['args']) && is_array($job['args']) ? $job['args'] : array();
	$vals = isset($args['values']) && is_array($args['values']) ? $args['values'] : array();
	// parametros se ejecuta con eval() en modules.php; home y publico abren el módulo a la portada o a anónimos.
	foreach (array('parametros', 'home') as $k) if (array_key_exists($k, $vals)) mcpw_fail('Campo no permitido en la entrada de menú: '.$k.'.');
	if (array_key_exists('publico', $vals) && (string)$vals['publico'] !== '0') mcpw_fail('Las entradas de menú creadas por MCP no pueden ser públicas.');
	if (array_key_exists('directorio', $vals) && !mcp_dev_dir_ok((string)$vals['directorio'])) mcpw_fail('Carpeta no permitida para el generador.');
	if ($action !== 'create') {
		$k = isset($args['key']) ? $args['key'] : null;
		$id = is_array($k) ? (isset($k['idmodulo']) ? $k['idmodulo'] : null) : $k;
		$r = (is_int($id) || ctype_digit((string)$id)) ? mcp_one('SELECT directorio FROM `'.mcp_const_mod('_DBT_MODULES', 'modulos').'` WHERE idmodulo=?', 'i', array((int)$id)) : null;
		if (!$r || !mcp_dev_dir_ok((string)$r['directorio'])) mcpw_fail('Esa entrada de menú no es de un módulo que el generador pueda tocar.');
	}
	return true;
}

/* Se llama desde mcpw_after_boot para las acciones del generador. */
function mcpw_dev_boot($job) {
	$S =& mcpw_state();
	$genrow = mcpw_dev_gate();
	$a = $S['args'];
	switch ($S['action']) {
		case 'dev_schema': mcpw_finish(mcpw_dev_schema($a));
		case 'dev_ddl': mcpw_finish(mcpw_dev_ddl($a));
		case 'gen_restore': mcpw_finish(mcpw_dev_restore($a));
	}
	// gen_form / gen_write: phpGenRAD por el router de RAD (modules.php).
	$dir = isset($a['dir']) ? (string)$a['dir'] : ''; $file = isset($a['file']) ? (string)$a['file'] : '';
	if (!mcp_dev_dir_ok($dir) || !mcp_dev_name_ok($file)) mcpw_fail('Carpeta o fichero no permitidos para el generador.');
	$p = mcp_dev_paths($dir, $file);
	// RAD 3: generador nuevo (lib.modulo.php), sin pasar por formularios web.
	if (mcpw_dev_gen3()) {
		mcpw_dev_uncache($p);
		if ($S['action'] === 'gen_form') mcpw_finish(array('form' => mcpw_gen3_form($a, $dir, $file, $p)));
		mcpw_finish(mcpw_gen3_write($a, $dir, $file, $p));
	}
	$params = array('V_dir' => 'phpGenRAD', 'V_mod' => 'indexRAD', 'V_idmod' => (string)$genrow['idmodulo'],
		'name' => 'phpGenRAD', 'file' => 'indexRAD', 'idmod' => (string)$genrow['idmodulo'],
		'blocksoff' => 'x');
	// Sin headeroff/footeroff/menuoff: genmod los copiaría al módulo generado ($headeroff = "x"...)
	// y genform marcaría "Menu OFF" por defecto.
	$S['mod'] = array('idmod' => (int)$genrow['idmodulo'], 'dir' => 'phpGenRAD', 'file' => 'indexRAD', 'title' => 'Generador');
	$S['gen'] = array('dir' => $dir, 'file' => $file, 'paths' => $p, 'start' => time());
	mcpw_dev_uncache($p);

	if ($S['action'] === 'gen_form') {
		$mode = isset($a['mode']) ? $a['mode'] : '';
		$params['V_submod'] = 'genform';
		if ($mode === 'edit') {
			if (!is_file($p['prj'])) mcpw_fail('Ese módulo no tiene proyecto del generador (.prj.php): no se puede modificar por MCP.');
			$params['modulesdir'] = $dir;
			$params['project_file'] = $file.'.prj.php';
			$add = isset($a['add_columns']) && is_array($a['add_columns']) ? $a['add_columns'] : array();
			if ($add) {
				$params['addtablefields'] = 'x'; $params['conf'] = 'x';
				foreach ($add as $c) { if (!mcp_dev_ident_ok($c)) mcpw_fail('Columna no válida.'); $params['F_'.$c] = '1'; }
			}
		} elseif ($mode === 'new') {
			$t = isset($a['table']) ? (string)$a['table'] : '';
			if (mcp_dev_table_denied($t)) mcpw_fail('Tabla no permitida para el generador.');
			if (!in_array($t, mcpw_dev_tables(), true)) mcpw_fail('La tabla '.$t.' no existe.');
			if (is_file($p['prj']) || is_file($p['php'])) mcpw_fail('Ya existe un módulo modules/'.$dir.'/'.$file.'.php: usa dev_update_module.');
			// Lo mismo que el paso "confirm" de pregen.php: campos de la tabla con sql_metadata().
			global $RAD_dbi;
			$info = sql_metadata($t, $RAD_dbi);
			if (!$info) mcpw_fail('No se pudo leer la estructura de la tabla.');
			$ids = array();
			foreach ($info as $i => $c) {
				if ($c['auto_increment'] != '') $c['type'] = 'auto_increment';
				$params['NAME'.$i] = $c['name']; $params['ORDERBY'.$i] = $c['name']; $params['LENGTH'.$i] = $c['len'];
				$params['TYPE'.$i] = $c['type']; $params['DTYPE'.$i] = $c['type']; $params['NONEW'.$i] = '';
				$params['CANBENULL'.$i] = $c['null'] == 'yes' ? 'on' : ''; $params['FLAGS'.$i] = $c['flags'];
				if ($c['key'] != '') $ids[] = $c['name'];
			}
			if (!$ids) foreach ($info as $c) $ids[] = $c['name'];
			$params += array('opt' => '', 'GEN_themefile' => '', 'hostname' => '', 'dbusername' => '', 'dbpassword' => '',
				'dbtype' => strtolower(_DEF_dbtype), 'dbname' => _DEF_dbname, 'tablename' => $t, 'tablenames' => '',
				'modulesdirform' => $dir, 'filename' => $file, 'tableConfig' => '', 'fieldConfig' => '', 'tableUser' => '',
				'fieldUser' => '', 'fieldPass' => '', 'security' => '', 'browsetype' => '', 'RAD' => 'x', 'idnames' => implode(',', $ids));
		} else mcpw_fail('Modo no válido.');
		mcpw_inject($params, true);
		return;
	}

	// gen_write
	$pairs = isset($a['fields']) && is_array($a['fields']) ? $a['fields'] : array();
	$why = mcpw_dev_check_pairs($pairs, $dir, $file);
	if ($why !== '') mcpw_fail('Formulario del generador no válido: '.$why);
	$S['gen']['history'] = mcpw_dev_backup($dir, $file, isset($a['reason']) ? (string)$a['reason'] : '');
	$S['gen']['existed'] = is_file($p['php']);
	clearstatcache();
	$S['gen']['mtime'] = is_file($p['php']) ? filemtime($p['php']) : 0;
	$vals = array();
	foreach ($pairs as $pv) $vals[$pv[0]] = $pv[1];
	$params['V_submod'] = 'genmod';
	mcpw_inject($vals, true);
	mcpw_inject($params, true);
}

/* Al terminar el proceso (shutdown): leer el formulario o comprobar la escritura. */
function mcpw_dev_shutdown($out) {
	$S =& mcpw_state();
	if (mcpw_output_denied($out)) return; // lo trata mcpw_shutdown
	if ($S['action'] === 'gen_form') {
		$form = mcpw_dev_parse_form($out, 'GEN');
		if ($form === null) {
			$txt = trim(mcp_html2text($out, 600));
			$S['done'] = true; $S['ok'] = false;
			$S['error'] = 'El Generador no devolvió su formulario.'.($txt !== '' ? ' Mensaje: '.$txt : '');
			return;
		}
		$S['done'] = true; $S['ok'] = true;
		$S['result'] = array('form' => $form);
		return;
	}
	if ($S['action'] === 'gen_write') {
		clearstatcache();
		$p = $S['gen']['paths'];
		$okphp = is_file($p['php']) && filemtime($p['php']) >= $S['gen']['start'] - 1;
		$okprj = is_file($p['prj']) && filemtime($p['prj']) >= $S['gen']['start'] - 1;
		$src = $okphp ? (string)@file_get_contents($p['php']) : '';
		if ($okphp && $okprj && strpos($src, '$fields[') !== false) {
			@chmod($p['php'], 0644); @chmod($p['prj'], 0644);
			mcpw_dev_uncache($p);
			$S['done'] = true; $S['ok'] = true;
			$S['result'] = array('written' => array('modules/'.$S['gen']['dir'].'/'.$S['gen']['file'].'.php', 'modules/'.$S['gen']['dir'].'/'.$S['gen']['file'].'.prj.php'),
				'history_id' => $S['gen']['history'], 'php_bytes' => strlen($src));
			return;
		}
		$S['done'] = true; $S['ok'] = false;
		$S['error'] = 'El Generador no escribió el módulo. '.trim(mcp_html2text($out, 400));
	}
}

/* ------------------------------------------------------------ esquema */

function mcpw_dev_tables() {
	$out = array();
	foreach (mcp_all('SHOW TABLES') as $r) $out[] = (string)reset($r);
	return $out;
}

/* Módulos generados (RAD 2: con .prj.php) en carpetas permitidas: dir, file, tabla. */
function mcpw_dev_projects() {
	if (mcpw_dev_gen3()) return mcpw_gen3_projects();
	$out = array();
	foreach ((array)glob(MCP_DOCROOT.'/modules/*/*.prj.php') as $f) {
		$dir = basename(dirname($f)); $file = substr(basename($f), 0, -8);
		if (!mcp_dev_dir_ok($dir) || !mcp_dev_name_ok($file)) continue;
		$src = (string)@file_get_contents($f, false, null, 0, 4000);
		$t = preg_match('/\$tablename\s*=\s*"([A-Za-z0-9_]+)"/', $src, $m) ? $m[1] : '';
		$out[] = array('directory' => $dir, 'file' => $file, 'table' => $t);
	}
	return $out;
}

function mcpw_dev_schema($a) {
	global $RAD_dbi;
	$t = isset($a['table']) ? (string)$a['table'] : '';
	$T = mcp_const_mod('_DBT_MODULES', 'modulos');
	$projects = mcpw_dev_projects();
	$reg = array();
	foreach (mcp_all("SELECT idmodulo, directorio, fichero, grupomenu, literalmenu, activo, visible, perfiles FROM `$T` WHERE fichero<>'' AND fichero IS NOT NULL") as $r)
		$reg[$r['directorio'].'/'.$r['fichero']] = array('idmod' => (int)$r['idmodulo'], 'group' => (string)$r['grupomenu'], 'label' => (string)$r['literalmenu'],
			'active' => $r['activo'] == '1', 'visible' => $r['visible'] == '1', 'profiles' => array_values(array_filter(explode(',', (string)$r['perfiles']))));
	foreach ($projects as $i => $p) $projects[$i]['menu'] = isset($reg[$p['directory'].'/'.$p['file']]) ? $reg[$p['directory'].'/'.$p['file']] : null;
	if ($t === '') {
		$tables = array();
		foreach (mcpw_dev_tables() as $n) if (!mcp_dev_table_denied($n)) $tables[] = $n;
		$prof = array();
		foreach (mcp_all('SELECT * FROM `'.mcp_const_mod('_DBT_PROFILES', 'perfiles').'`') as $r) {
			$code = isset($r['perfil']) ? $r['perfil'] : reset($r);
			$label = '';
			foreach (array('nombre', 'literal', 'descripcion', 'perfilnombre') as $k) if (isset($r[$k]) && $r[$k] !== '') { $label = $r[$k]; break; }
			$prof[] = array('code' => (string)$code, 'name' => mcp_utf8((string)$label));
		}
		$groups = array();
		foreach (mcp_all("SELECT grupomenu, MIN(orden) o FROM `$T` WHERE (fichero='' OR fichero IS NULL) AND grupomenu<>'' AND grupomenu IS NOT NULL GROUP BY grupomenu ORDER BY o") as $r)
			$groups[] = mcp_utf8((string)$r['grupomenu']);
		return array('tables' => $tables, 'profiles' => $prof, 'menu_groups' => $groups, 'generated_modules' => $projects,
			'denied_directories' => array_values((array)mcp_cfg('dev_denied_dirs')));
	}
	if (!mcp_dev_ident_ok($t) || !in_array($t, mcpw_dev_tables(), true)) mcpw_fail('La tabla '.$t.' no existe.');
	$cols = array();
	foreach (mcp_all('SHOW FULL COLUMNS FROM `'.$t.'`') as $c) {
		$cols[] = array('name' => $c['Field'], 'type' => $c['Type'], 'nullable' => $c['Null'] === 'YES', 'key' => $c['Key'],
			'default' => $c['Default'], 'extra' => $c['Extra'], 'comment' => mcp_utf8((string)$c['Comment']),
			'blocked' => mcp_field_blocked($t, $c['Field']));
	}
	$used = array();
	foreach ($projects as $p) if (strcasecmp($p['table'], $t) === 0) $used[] = $p;
	return array('table' => $t, 'columns' => $cols, 'can_generate' => !mcp_dev_table_denied($t), 'can_add_columns' => !mcp_dev_table_noalter($t),
		'modules' => $used);
}

/* ---------------------------------------------------------------- DDL */

function mcpw_dev_ddl($a) {
	global $RAD_dbi;
	$op = isset($a['op']) ? $a['op'] : '';
	$t = isset($a['table']) ? (string)$a['table'] : '';
	$cols = isset($a['columns']) ? $a['columns'] : array();
	if (!in_array($op, array('create', 'add'), true)) mcpw_fail('Operación no válida.');
	if (mcp_dev_table_denied($t)) mcpw_fail('Tabla no permitida para el generador.');
	$exists = false;
	foreach (mcpw_dev_tables() as $n) if (strcasecmp($n, $t) === 0) $exists = true;
	if ($op === 'create' && $exists) mcpw_fail('La tabla '.$t.' ya existe.');
	if ($op === 'add') {
		if (!$exists) mcpw_fail('La tabla '.$t.' no existe.');
		if (mcp_dev_table_noalter($t)) mcpw_fail('A esa tabla no se le pueden añadir columnas por MCP.');
		$have = array();
		foreach (mcp_all('SHOW COLUMNS FROM `'.$t.'`') as $c) $have[strtolower($c['Field'])] = true;
		foreach ((array)$cols as $c) if (is_array($c) && isset($c['name']) && is_string($c['name']) && isset($have[strtolower($c['name'])])) mcpw_fail('La columna '.$c['name'].' ya existe.');
	}
	$esc = function ($s) use ($RAD_dbi) { return mysqli_real_escape_string($RAD_dbi, $s); };
	$d = mcp_dev_build_ddl($op, $t, $cols, $esc);
	if ($d['error'] !== '') mcpw_fail($d['error']);
	$ok = $RAD_dbi->query($d['sql']);
	if (!$ok) {
		error_log('RAD MCP dev_ddl: '.$RAD_dbi->error);
		mcpw_fail('MySQL rechazó la sentencia: '.mcp_safe_msg($RAD_dbi->error, 200));
	}
	// Al log SQL de RAD, con el usuario real (RAD_printLog solo registra INSERT/UPDATE/DELETE de sql_query).
	if (function_exists('RAD_printLog')) @RAD_printLog($d['sql']);
	return array('ok' => true, 'sql' => $d['sql']);
}

/* ------------------------------------------------------------ versiones */

function mcpw_dev_backup($dir, $file, $reason) {
	$p = mcp_dev_paths($dir, $file);
	$prj = is_file($p['prj']) ? (string)file_get_contents($p['prj']) : null;
	$php = is_file($p['php']) ? (string)file_get_contents($p['php']) : null;
	if ($prj === null && $php === null) return null;
	$user = base64_decode(getSessionVar('SESSION_user'));
	$r = mcp_exec('INSERT INTO mcp_devhistory (ts, usuario, directorio, fichero, motivo, prj, php) VALUES (?, ?, ?, ?, ?, ?, ?)', 'sssssss',
		array(mcp_now(), $user, $dir, $file, mb_substr($reason, 0, 250, 'UTF-8'), $prj, $php));
	if (!$r) mcpw_fail('No se pudo guardar la versión anterior del módulo: no se modifica.');
	$id = (int)$r['id'];
	$keep = max(1, (int)mcp_cfg('dev_history_keep', 20));
	$old = mcp_all('SELECT id FROM mcp_devhistory WHERE directorio=? AND fichero=? ORDER BY id DESC LIMIT 1000 OFFSET '.$keep, 'ss', array($dir, $file));
	foreach ($old as $o) mcp_exec('DELETE FROM mcp_devhistory WHERE id=?', 'i', array((int)$o['id']));
	return $id;
}

function mcpw_dev_restore($a) {
	$dir = isset($a['dir']) ? (string)$a['dir'] : ''; $file = isset($a['file']) ? (string)$a['file'] : '';
	if (!mcp_dev_dir_ok($dir) || !mcp_dev_name_ok($file)) mcpw_fail('Carpeta o fichero no permitidos para el generador.');
	$id = isset($a['version']) ? (int)$a['version'] : 0;
	$h = mcp_one('SELECT * FROM mcp_devhistory WHERE id=? AND directorio=? AND fichero=?', 'iss', array($id, $dir, $file));
	if (!$h) mcpw_fail('Esa versión no existe para este módulo.');
	$p = mcp_dev_paths($dir, $file);
	$cur = mcpw_dev_backup($dir, $file, 'antes de restaurar la versión '.$id);
	foreach (array('prj', 'php') as $k) {
		if ($h[$k] === null) { if (is_file($p[$k])) @unlink($p[$k]); continue; }
		if (@file_put_contents($p[$k], $h[$k], LOCK_EX) === false) mcpw_fail('No se pudo escribir modules/'.$dir.'/'.basename($p[$k]).'.');
		@chmod($p[$k], 0644);
		mcpw_dev_uncache(array($p[$k]));
	}
	return array('restored' => $id, 'saved_current_as' => $cur);
}

/* ---------------------------------------------- comprobación del formulario */

function mcpw_dev_check_pairs($pairs, $dir, $file) {
	if (!$pairs || count($pairs) > 5000) return 'vacío o demasiado grande';
	$top = array('modulesdir', 'numf', 'coment', 'GEN_themefile', 'V0_dbname', 'hostname', 'dbusername', 'dbpassword', 'GEN_dbtype',
		'tablename', 'defaultfilter', 'orderby', 'idnames', 'prefix', 'GEN_title', 'browsetreefield', 'browsetreefieldparent', 'calendarfields',
		'browsetype', 'V_rowsinsertend', 'V_rowsinsert', 'rows_limit', 'V_colsdetail', 'V_colsedit', 'defaultfunc', 'RAD', 'security',
		'logsql', 'verbose_queries', 'tableConfig', 'fieldConfig', 'tableUser', 'fieldUser', 'fieldPass',
		'menubackup', 'menubrowse', 'menuminisearch', 'menudetail', 'menusearch', 'menuprint', 'menunew', 'menuedit', 'menudelete',
		'menujump', 'menusend', 'menubletter', 'menureport', 'menubarcode', 'menuoff', 'menutree', 'menucalendar');
	$filekeys = array('JS', 'GENUTIL', 'SQL', 'DELETE', 'UPDATE', 'INSERT', 'HEADER', 'MENU', 'ERROR', 'BACKUP', 'BROWSE', 'DRECORD', 'EFORM', 'SFORM', 'FOOTER');
	$per = array('FIELDORDER', 'TITLE', 'NAME', 'LENGTH', 'ILENGTH', 'TYPE', 'DTYPE', 'ORDERBY', 'CANBENULL', 'EXTRA', 'OVERLAP', 'SEARCHABLE',
		'VDEFAULT', 'BROWSABLE', 'VONFOCUS', 'VONCHANGE', 'VONBLUR', 'BROWSEDIT', 'HELP', 'DESCRIPTION', 'FIELDEDIT', 'FUNCNEW', 'FUNCLINK',
		'READONLY', 'NONEW', 'NODETAIL', 'NOEDIT', 'COLEDIT', 'NOINSERT', 'ROWEDIT', 'NOUPDATE', 'COLDETAIL', 'NOPRINT', 'ROWDETAIL',
		'BROWSESEARCH', 'V_COLSEDIT', 'V_COLSDETAIL', 'LISTA', 'FLAGS');
	$seen = array(); $byidx = array();
	foreach ($pairs as $pv) {
		if (!is_array($pv) || count($pv) !== 2 || !is_string($pv[0]) || !is_string($pv[1])) return 'par no válido';
		list($n, $v) = $pv;
		if (preg_match('/^([A-Z_]+?)(\d{1,4})$/', $n, $m) && in_array($m[1], $per, true)) { $byidx[(int)$m[2]][$m[1]] = $v; }
		elseif (preg_match('/^('.implode('|', $filekeys).')_(S|D|OT)$/', $n, $m)) {
			if ($m[2] === 'S' && !preg_match('#^phpRAD/RAD_[A-Za-z_]+\.php$#', $v)) return 'ruta de motor no válida';
			if ($m[2] === 'D' && !preg_match('/^RAD_[A-Za-z_]+\.php$/', $v)) return 'ruta de motor no válida';
			if ($m[2] === 'OT' && !preg_match('/^[a-z]{0,10}$/', $v)) return 'opción de motor no válida';
		} elseif (!in_array($n, $top, true)) return 'campo desconocido '.$n;
		if (!mcp_dev_passthru_ok($n, $v)) return 'valor no admitido en '.$n;
		$seen[$n] = $v;
	}
	foreach (array('hostname', 'dbusername', 'dbpassword', 'V0_dbname') as $k) if (isset($seen[$k]) && $seen[$k] !== '') return 'conexión de BD no admitida';
	foreach ($filekeys as $k) if (!isset($seen[$k.'_S']) || $seen[$k.'_S'] === '') return 'falta la ruta del motor '.$k;
	if (!isset($seen['prefix']) || $seen['prefix'] !== $file) return 'fichero distinto del pedido';
	if (!isset($seen['modulesdir']) || $seen['modulesdir'] !== $dir) return 'carpeta distinta de la pedida';
	foreach ($pairs as $pv) if ($pv[0] === 'modulesdir' && $pv[1] !== $dir) return 'carpeta distinta de la pedida';
	if (!isset($seen['tablename']) || mcp_dev_table_denied($seen['tablename'])) return 'tabla no permitida';
	if (isset($seen['GEN_themefile']) && $seen['GEN_themefile'] !== '' && !preg_match('/^[A-Za-z0-9_]+\.php$/', $seen['GEN_themefile'])) return 'tema no válido';
	foreach (array('rows_limit', 'V_colsdetail', 'V_colsedit', 'numf', 'V_rowsinsert') as $k) if (isset($seen[$k]) && $seen[$k] !== '' && !ctype_digit($seen[$k])) return $k.' no numérico';
	if (isset($seen['security']) && !preg_match('/^[0-2]?$/', $seen['security'])) return 'security no válido';
	if (isset($seen['idnames']) && !preg_match('/^[A-Za-z0-9_]+(,[A-Za-z0-9_]+)*$/', $seen['idnames'])) return 'clave no válida';
	foreach ($byidx as $i => $f) {
		$name = isset($f['NAME']) ? $f['NAME'] : '';
		if ($name === '') continue;
		$dtype = isset($f['DTYPE']) ? $f['DTYPE'] : '';
		// EXTRA solo es un fichero (que RAD incluye) con DTYPE function. Con TYPE function y un widget de búsqueda
		// (popupdb...) es tabla:clave:literal, como en los módulos antiguos de RAD 2.
		if ($dtype === 'function') {
			if (!preg_match('#^([A-Za-z0-9_]+/)?[A-Za-z0-9_]+$#', $name)) return 'nombre de campo función no válido';
			$ex = isset($f['EXTRA']) ? $f['EXTRA'] : '';
			if ($ex !== '' && (!preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./-]*\.php$#', $ex) || strpos($ex, '..') !== false)) return 'fichero de campo función no válido';
		} elseif (!preg_match('/^[A-Za-z0-9_]+$/', $name)) return 'nombre de campo no válido';
		foreach (array('TYPE', 'DTYPE') as $k) if (isset($f[$k]) && !preg_match('/^[A-Za-z_]*$/', $f[$k])) return $k.' no válido';
		if (isset($f['VDEFAULT']) && substr(ltrim($f['VDEFAULT']), 0, 1) === "'") return 'valor por defecto no admitido (RAD lo ejecutaría como SQL)';
		foreach (array('LENGTH', 'FIELDORDER', 'COLEDIT', 'ROWEDIT', 'COLDETAIL', 'ROWDETAIL', 'V_COLSEDIT', 'V_COLSDETAIL') as $k)
			if (isset($f[$k]) && $f[$k] !== '' && !ctype_digit($f[$k])) return $k.' no numérico';
		if (isset($f['ILENGTH']) && $f['ILENGTH'] !== '' && !preg_match('/^\d+(x\d+)?$/', $f['ILENGTH'])) return 'ILENGTH no válido';
	}
	return '';
}

/* ------------------------------------------------------------- formulario */

/*
 * Lee un formulario HTML (el GEN de genform) como lo enviaría un navegador.
 * Devuelve lista de array(nombre, valor, tipo, marcado, valor_si_marcado) o null.
 */
function mcpw_dev_parse_form($html, $fname) {
	// Atributos entre comillas pueden llevar ">" (genform pinta el filtro sin escapar: VALUE="estado<>'x'").
	$AT = '((?:"[^"]*"|\'[^\']*\'|[^\'">])*)';
	if (!preg_match_all('/<form\b'.$AT.'>(.*?)<\/form>/is', $html, $fm, PREG_SET_ORDER)) return null;
	$dec = function ($s) { return html_entity_decode($s, ENT_QUOTES, 'UTF-8'); };
	$attr = function ($a, $name) use ($dec) {
		if (!preg_match('/(?:^|\s)'.$name.'\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]*)/i', $a, $m)) return null;
		$v = $m[1];
		if ($v !== '' && ($v[0] === '"' || $v[0] === "'")) $v = substr($v, 1, -1);
		return $dec($v);
	};
	foreach ($fm as $f) {
		$n = $attr($f[1], 'name');
		if ($n !== $fname) continue;
		$out = array();
		preg_match_all('/<(input|select|textarea)\b'.$AT.'>(.*?)(?=<input\b|<select\b|<textarea\b|<\/select>|<\/textarea>|$)/is', $f[2], $mm, PREG_SET_ORDER);
		foreach ($mm as $m) {
			$tag = strtolower($m[1]); $a = $m[2]; $rest = $m[3];
			$name = $attr($a, 'name');
			if ($name === null || $name === '') continue;
			$type = strtolower((string)$attr($a, 'type'));
			if ($tag === 'input') {
				if ($type === '') $type = 'text';
				if (in_array($type, array('submit', 'button', 'reset', 'image'), true)) continue;
				$v = (string)$attr($a, 'value');
				if ($type === 'checkbox' || $type === 'radio') {
					$chk = (bool)preg_match('/(?:^|\s)checked\b/i', $a);
					$out[] = array($name, $chk ? ($v === '' ? 'on' : $v) : null, $type, $chk, $v === '' ? 'on' : $v);
				} else $out[] = array($name, $v, $type, true, $v);
			} elseif ($tag === 'select') {
				preg_match_all('/<option\b'.$AT.'>/i', $rest, $oo);
				$first = null; $sel = null;
				foreach ($oo[1] as $o) {
					$ov = $attr($o, 'value'); if ($ov === null) $ov = '';
					if ($first === null) $first = $ov;
					if ($sel === null && preg_match('/(?:^|\s)selected\b/i', $o)) $sel = $ov;
				}
				$v = $sel !== null ? $sel : (string)$first;
				$out[] = array($name, $v, 'select', true, $v);
			} else {
				$out[] = array($name, $dec($rest), 'textarea', true, $dec($rest));
			}
		}
		return $out;
	}
	return null;
}
