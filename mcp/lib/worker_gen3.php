<?php
/*
 * Ejecutor: generador por MCP con el phpGenRAD de RAD 3 (lib.modulo.php + lib.gen3.php).
 *
 * En RAD 3 ya no hay .prj.php ni genform/genmod: el proyecto de un módulo se lee de su X.php
 * con RAD_cargaProyecto() (sin ejecutarlo) y se escribe con RAD_escribeModulo() (vía G3_graba).
 * Para no cambiar las herramientas dev_* (lib/dev.php trabaja sobre el formulario GEN de genform),
 * aquí se traduce el proyecto a ese mismo formulario y, al grabar, el formulario vuelve a proyecto
 * con RAD_proyectoDesdeForm(), la función que el propio generador usa para lo mismo.
 *
 * Seguridad: RAD_escribeModulo solo escapa las comillas al escribir los textos dentro de "..." y
 * escribe SIN comillas un título que empieza por "_" (constante de idioma). Todo valor pasa por
 * mcp_dev_passthru_ok() (sin $ \ ` <? ?>) y un título con "_" inicial solo se admite si ya estaba así.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

function mcpw_gen3_dir() { return MCP_DOCROOT.'/modules/phpGenRAD'; }

/* true si este RAD trae el generador 3 (lib.modulo.php y lib.gen3.php). */
function mcpw_dev_gen3() {
	static $r = null;
	if ($r === null) $r = is_file(mcpw_gen3_dir().'/lib.modulo.php') && is_file(mcpw_gen3_dir().'/lib.gen3.php');
	return $r;
}

function mcpw_gen3_load() {
	static $done = false;
	if ($done) return;
	$done = true;
	include_once mcpw_gen3_dir().'/lib.gen3.php'; // incluye lib.modulo.php y lib.tipos.php
	if (!function_exists('RAD_cargaProyecto') || !function_exists('G3_graba')) mcpw_fail('No se pudo cargar el generador de RAD 3.');
}

/* Módulos generados (RAD 3: X.php con "Build by RAD") en carpetas permitidas: dir, file, tabla. */
function mcpw_gen3_projects() {
	mcpw_gen3_load();
	$out = array();
	foreach ((array)glob(MCP_DOCROOT.'/modules/*', GLOB_ONLYDIR) as $d) {
		$dir = basename($d);
		if (!mcp_dev_dir_ok($dir)) continue;
		foreach (RAD_listaModulos($d) as $fn) {
			$file = preg_replace('/(\.prj)?\.php$/', '', $fn);
			if (!mcp_dev_name_ok($file)) continue;
			$src = (string)@file_get_contents($d.'/'.$fn, false, null, 0, 6000);
			$t = preg_match('/\$tablename\s*=\s*"([A-Za-z0-9_]+)"/', $src, $m) ? $m[1] : '';
			$out[] = array('directory' => $dir, 'file' => $file, 'table' => $t);
		}
	}
	return $out;
}

/* Valor de proyecto "activado" (los X.php dan true/false; un proyecto nuevo, "x"). */
function mcpw_gen3_on($v) { return $v !== '' && $v !== null && $v !== false && $v !== 'false' && $v !== '0'; }

function mcpw_gen3_topbools() {
	return array('menubrowse', 'menuminisearch', 'menutree', 'menubackup', 'menudetail', 'menusearch', 'menusend', 'menuprint', 'menunew',
		'menuedit', 'menudelete', 'menureport', 'menubarcode', 'menujump', 'menubletter', 'menucalendar', 'logsql', 'verbose_queries', 'RAD');
}
function mcpw_gen3_toptexts() {
	return array('tablename', 'idnames', 'orderby', 'defaultfilter', 'rows_limit', 'V_colsedit', 'V_colsdetail', 'security', 'browsetype',
		'browsetreefield', 'browsetreefieldparent', 'calendarfields', 'V_rowsinsert', 'V_rowsinsertend', 'tableConfig', 'fieldConfig',
		'tableUser', 'fieldUser', 'fieldPass');
}

/* Proyecto de RAD 3 => formulario GEN (lista de [nombre, valor, tipo, marcado, valor_si_marcado]). */
function mcpw_gen3_to_form($P, $dir, $file) {
	$F = array();
	$t = function ($n, $v, $type = 'text') use (&$F) { $v = (string)$v; $F[] = array($n, $v, $type, true, $v); };
	$c = function ($n, $on, $onv) use (&$F) { $F[] = array($n, $on ? $onv : null, 'checkbox', (bool)$on, $onv); };
	$t('prefix', $file); $t('modulesdir', $dir);
	$t('GEN_title', isset($P['title']) ? $P['title'] : '');
	foreach (mcpw_gen3_toptexts() as $k) $t($k, isset($P[$k]) && !is_bool($P[$k]) ? $P[$k] : '');
	$t('defaultfunc', isset($P['defaultfunc']) ? $P['defaultfunc'] : '', 'select');
	$t('coment', isset($P['coment']) ? $P['coment'] : '', 'textarea');
	foreach (mcpw_gen3_topbools() as $k) $c($k, mcpw_gen3_on(isset($P[$k]) ? $P[$k] : ''), 'x');
	$bools = $GLOBALS['RAD_PROPSBOOL'];
	foreach (array_values($P['campos']) as $i => $C) {
		$t('FIELDORDER'.$i, '');
		foreach ($GLOBALS['RAD_PROPS'] as $k => $prop) {
			$v = isset($C[$k]) ? (string)$C[$k] : '';
			if (in_array($k, $bools, true)) {
				if ($k === 'ORDERBY') $c('ORDERBY'.$i, $v !== '', $v !== '' ? $v : (string)$C['NAME']);
				else $c($k.$i, $v !== '', 'on');
			} else $t($k.$i, $v, in_array($k, array('TYPE', 'DTYPE'), true) ? 'select' : 'text');
		}
	}
	$t('numf', (string)count($P['campos']));
	return $F;
}

/* Listas de BD que propone el generador (claves ajenas) hacia tablas que el MCP no deja usar: fuera. */
function mcpw_gen3_sanitize_new(&$C) {
	if (!in_array($C['DTYPE'], mcp_dev_dblist_widgets(), true)) return;
	$p = explode(':', (string)$C['EXTRA']);
	$bad = count($p) < 3 || mcp_dev_table_denied($p[0]);
	if (!$bad) foreach (explode(',', $p[1].','.$p[2]) as $col) if (mcp_field_blocked($p[0], $col)) $bad = true;
	if ($bad) { $C['DTYPE'] = 'stand'; $C['EXTRA'] = ''; $C['FUNCLINK'] = ''; }
}

/* gen_form: formulario del módulo (edit, con columnas añadidas si se piden) o de uno nuevo (new). */
function mcpw_gen3_form($a, $dir, $file, $p) {
	mcpw_gen3_load();
	$mode = isset($a['mode']) ? $a['mode'] : '';
	if ($mode === 'edit') {
		if (!RAD_esModuloRAD($p['php']) && !is_file($p['prj'])) mcpw_fail('Ese fichero no es un módulo generado por RAD: no se puede modificar por MCP.');
		$P = RAD_cargaProyecto($p['php']);
		if (!$P || empty($P['campos'])) mcpw_fail('No se pudo leer la definición del módulo.');
		$add = isset($a['add_columns']) && is_array($a['add_columns']) ? $a['add_columns'] : array();
		if ($add) {
			$t = (string)$P['tablename'];
			$cols = array(); foreach (G3_columnas($t) as $col) $cols[strtolower($col['name'])] = $col;
			$fk = G3_clavesAjenas($t, $dir);
			foreach ($add as $cn) {
				if (!mcp_dev_ident_ok($cn) || !isset($cols[strtolower($cn)])) mcpw_fail('Columna no válida: '.$cn.'.');
				$C = G3_campoDeColumna($cols[strtolower($cn)], $fk);
				mcpw_gen3_sanitize_new($C);
				$P['campos'][] = $C;
			}
		}
		return mcpw_gen3_to_form($P, $dir, $file);
	}
	if ($mode === 'new') {
		$t = isset($a['table']) ? (string)$a['table'] : '';
		if (mcp_dev_table_denied($t)) mcpw_fail('Tabla no permitida para el generador.');
		if (!in_array($t, mcpw_dev_tables(), true)) mcpw_fail('La tabla '.$t.' no existe.');
		if (is_file($p['prj']) || is_file($p['php'])) mcpw_fail('Ya existe un módulo modules/'.$dir.'/'.$file.'.php: usa dev_update_module.');
		$P = G3_proyectoNuevo($dir, $file, $t, G3_tituloDeNombre($file));
		if (empty($P['campos'])) mcpw_fail('No se pudo leer la estructura de la tabla.');
		foreach ($P['campos'] as $i => $C) { mcpw_gen3_sanitize_new($C); $P['campos'][$i] = $C; }
		return mcpw_gen3_to_form($P, $dir, $file);
	}
	mcpw_fail('Modo no válido.');
}

/* Comprobación del formulario que llega para grabar (equivale a mcpw_dev_check_pairs del generador 2). */
function mcpw_gen3_check($pairs, $dir, $file, $old) {
	if (!$pairs || count($pairs) > 5000) return 'vacío o demasiado grande';
	$top = array_merge(array('prefix', 'modulesdir', 'GEN_title', 'defaultfunc', 'coment', 'numf'), mcpw_gen3_toptexts(), mcpw_gen3_topbools());
	$per = array_merge(array('FIELDORDER', 'FLAGS'), array_keys($GLOBALS['RAD_PROPS']));
	$oldtitles = array();
	if ($old) foreach ($old['campos'] as $C) $oldtitles[(string)$C['NAME']] = (string)$C['TITLE'];
	// Valores que ya estaban en el módulo (p. ej. un vdefault `time()` de EDISA): se conservan sin cambios aunque no se admitan nuevos.
	$oldtop = array(); $oldf = array();
	if ($old) {
		foreach ($top as $k) if (isset($old[$k]) && !is_bool($old[$k]) && !is_array($old[$k])) $oldtop[$k] = (string)$old[$k];
		if (isset($old['title'])) $oldtop['GEN_title'] = (string)$old['title'];
		foreach ($old['campos'] as $C) foreach ($C as $k => $v) if (!is_array($v) && !is_bool($v)) $oldf[(string)$C['NAME']][$k] = (string)$v;
	}
	$same = function ($name, $k, $v) use (&$oldf) { return $name !== '' && isset($oldf[$name][$k]) && $oldf[$name][$k] === $v && $v !== ''; };
	$seen = array(); $byidx = array();
	foreach ($pairs as $pv) {
		if (!is_array($pv) || count($pv) !== 2 || !is_string($pv[0]) || !is_string($pv[1])) return 'par no válido';
		list($n, $v) = $pv;
		if (preg_match('/^([A-Z_]+?)(\d{1,4})$/', $n, $m) && in_array($m[1], $per, true)) $byidx[(int)$m[2]][$m[1]] = $v;
		elseif (!in_array($n, $top, true)) return 'campo desconocido '.$n;
		elseif (!mcp_dev_passthru_ok($n, $v) && !(isset($oldtop[$n]) && $oldtop[$n] === $v)) return 'valor no admitido en '.$n;
		$seen[$n] = $v;
	}
	foreach ($byidx as $i => $f) {
		$name = isset($f['NAME']) ? $f['NAME'] : '';
		foreach ($f as $k => $v) if (!mcp_dev_passthru_ok($k.$i, $v) && !($k !== 'NAME' && $same($name, $k, $v))) return 'valor no admitido en '.$k.$i;
	}
	if (!isset($seen['prefix']) || $seen['prefix'] !== $file) return 'fichero distinto del pedido';
	if (!isset($seen['modulesdir']) || $seen['modulesdir'] !== $dir) return 'carpeta distinta de la pedida';
	if (!isset($seen['tablename']) || mcp_dev_table_denied($seen['tablename'])) return 'tabla no permitida';
	if ($old && strcasecmp((string)$old['tablename'], $seen['tablename']) !== 0) return 'no se puede cambiar la tabla del módulo';
	foreach (array('rows_limit', 'V_colsdetail', 'V_colsedit', 'numf', 'V_rowsinsert', 'V_rowsinsertend') as $k)
		if (isset($seen[$k]) && $seen[$k] !== '' && !ctype_digit($seen[$k])) return $k.' no numérico';
	if (isset($seen['security']) && !preg_match('/^[0-2]?$/', $seen['security'])) return 'security no válido';
	if (isset($seen['idnames']) && !preg_match('/^[A-Za-z0-9_]+(,[A-Za-z0-9_]+)*$/', $seen['idnames'])) return 'clave no válida';
	if (isset($seen['defaultfunc']) && !in_array($seen['defaultfunc'], array('', 'browse', 'browsetree', 'browsecalendar', 'detail', 'edit', 'searchform', 'search', 'print', 'new'), true)) return 'función inicial no válida';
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
		// RAD_escribeModulo escribe sin comillas (como código PHP) un título que empieza por "_".
		$ti = isset($f['TITLE']) ? $f['TITLE'] : '';
		if (substr($ti, 0, 1) === '_' && !(isset($oldtitles[$name]) && $oldtitles[$name] === $ti && preg_match('/^_[A-Za-z0-9_]+$/', $ti)))
			return 'el título de '.$name.' no puede empezar por _';
		if (isset($f['VDEFAULT']) && preg_match("/^\s*['`]/", $f['VDEFAULT']) && !$same($name, 'VDEFAULT', $f['VDEFAULT'])) return 'valor por defecto no admitido (RAD lo ejecutaría como SQL o PHP)';
		foreach (array('LENGTH', 'FIELDORDER', 'COLEDIT', 'ROWEDIT', 'COLDETAIL', 'ROWDETAIL', 'V_COLSEDIT', 'V_COLSDETAIL') as $k)
			if (isset($f[$k]) && $f[$k] !== '' && !ctype_digit($f[$k])) return $k.' no numérico';
		if (isset($f['ILENGTH']) && $f['ILENGTH'] !== '' && !preg_match('/^\d+(x\d+)?$/', $f['ILENGTH'])) return 'ILENGTH no válido';
	}
	return '';
}

/* gen_write: formulario => proyecto => X.php (con la versión anterior en mcp_devhistory). */
function mcpw_gen3_write($a, $dir, $file, $p) {
	mcpw_gen3_load();
	$pairs = isset($a['fields']) && is_array($a['fields']) ? $a['fields'] : array();
	$exists = is_file($p['php']);
	if ($exists && !RAD_esModuloRAD($p['php'])) mcpw_fail('Ese fichero no es un módulo generado por RAD: no se sobrescribe.');
	$old = ($exists || is_file($p['prj'])) ? RAD_cargaProyecto($p['php']) : null;
	$why = mcpw_gen3_check($pairs, $dir, $file, $old ? $old : null);
	if ($why !== '') mcpw_fail('Formulario del generador no válido: '.$why);

	// Variables que lee RAD_proyectoDesdeForm: limpias y luego las del formulario.
	$vals = array(); foreach ($pairs as $pv) $vals[$pv[0]] = $pv[1];
	$numf = max(isset($vals['numf']) ? (int)$vals['numf'] : 0, 0);
	foreach ($vals as $n => $v) if (preg_match('/^[A-Z_]+?(\d{1,4})$/', $n, $m)) $numf = max($numf, (int)$m[1] + 1);
	$keys = array_merge(array('title', 'menuoff', 'headeroff', 'footeroff', 'RAD_filtercolumns'), mcpw_gen3_toptexts(), mcpw_gen3_topbools(), array('defaultfunc', 'coment'));
	foreach ($keys as $k) $GLOBALS[$k] = '';
	for ($i = 0; $i < $numf + 3; $i++) { foreach (array_keys($GLOBALS['RAD_PROPS']) as $k) unset($GLOBALS[$k.$i]); unset($GLOBALS['FIELDORDER'.$i]); }
	foreach ($vals as $n => $v) { if ($n === 'GEN_title') $GLOBALS['title'] = $v; elseif ($n !== 'prefix' && $n !== 'modulesdir' && $n !== 'numf') $GLOBALS[$n] = $v; }
	$P = RAD_proyectoDesdeForm($numf);
	// Lo que el formulario no lleva (menuoff/headeroff/footeroff, RAD_filtercolumns...): como estaba.
	if ($old) foreach ($old as $k => $v) if ($k !== 'campos' && $k !== 'coment' && (!array_key_exists($k, $P) || in_array($k, array('menuoff', 'headeroff', 'footeroff'), true))) $P[$k] = $v;
	$P['modulesdir'] = $dir;
	if ($exists) $P = RAD_conservaOtras($P, $p['php']);
	if (empty($P['campos'])) mcpw_fail('El módulo quedaría sin campos.');

	$hist = mcpw_dev_backup($dir, $file, isset($a['reason']) ? (string)$a['reason'] : '');
	$d = MCP_DOCROOT.'/modules/'.$dir;
	if (!is_dir($d)) {
		if (!@mkdir($d, 0775)) mcpw_fail('No se puede crear la carpeta modules/'.$dir.'.');
		@file_put_contents($d.'/index.html', "<html></html>\n");
	}
	$prevsrc = $exists ? (string)file_get_contents($p['php']) : null;
	if (G3_graba($dir, $file, $P) === false) mcpw_fail('El generador no pudo escribir modules/'.$dir.'/'.$file.'.php.');
	clearstatcache();
	$src = (string)@file_get_contents($p['php']);
	$ok = strpos($src, 'RAD_modulo.php') !== false && strpos($src, 'RAD_campo(') !== false;
	if ($ok) { try { token_get_all($src, TOKEN_PARSE); } catch (\ParseError $e) { $ok = false; } }
	if (!$ok) {
		if ($prevsrc !== null) @file_put_contents($p['php'], $prevsrc, LOCK_EX); else @unlink($p['php']);
		mcpw_dev_uncache(array($p['php']));
		mcpw_fail('El módulo generado no es PHP válido: no se ha guardado.');
	}
	@chmod($p['php'], 0644);
	mcpw_dev_uncache(array($p['php']));
	return array('written' => array('modules/'.$dir.'/'.$file.'.php'), 'history_id' => $hist, 'php_bytes' => strlen($src), 'generator' => 'RAD 3');
}
