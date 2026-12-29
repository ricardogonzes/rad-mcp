<?php
/*
 * Herramientas del generador por MCP (permiso rad.dev).
 *
 * Crear tablas y crear o modificar módulos igual que en la web con phpGenRAD:
 * el ejecutor corre genform (que propone los campos como siempre), aquí se
 * aplican los cambios pedidos, validados uno a uno, y el ejecutor corre genmod
 * (RAD 2: genmod escribe .php y .prj.php; RAD 3: lib.gen3 escribe solo el .php, ver worker_gen3.php). La entrada de menú se da de alta con el CRUD
 * de admin/modulos. RAD decide si el usuario puede usar el Generador y
 * Administración → Módulos; el MCP solo añade límites (carpetas y tablas del
 * núcleo, nada de PHP ni JavaScript, entradas no públicas).
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }
require_once __DIR__.'/devcommon.php';

function mcp_dev_tools() {
	return array('dev_schema', 'dev_create_table', 'dev_add_columns', 'dev_get_module', 'dev_generate_module',
		'dev_update_module', 'dev_update_menu', 'dev_restore_module');
}
function mcp_dev_write_tools() {
	return array('dev_create_table', 'dev_add_columns', 'dev_generate_module', 'dev_update_module', 'dev_update_menu', 'dev_restore_module');
}

function mcp_dev_widgets() {
	return array('stand', 'num', 'text', 'texthtml', 'date', 'datetime', 'time', 'checkbox', 'plist', 'plistm', 'rlist',
		'plistdb', 'plistdbm', 'rlistdb', 'popupdb', 'bpopupdb', 'fpopupdb', 'fbpopupdb', 'checkboxdbm',
		'email', 'http', 'file', 'image', 'hidden', 'auto_increment');
}
function mcp_dev_field_bases() {
	return array('FIELDORDER', 'TITLE', 'NAME', 'LENGTH', 'ILENGTH', 'TYPE', 'DTYPE', 'ORDERBY', 'CANBENULL', 'EXTRA', 'OVERLAP', 'SEARCHABLE',
		'VDEFAULT', 'BROWSABLE', 'LISTA', 'BROWSEDIT', 'VONFOCUS', 'FIELDEDIT', 'VONCHANGE', 'READONLY', 'VONBLUR', 'NONEW', 'FUNCNEW',
		'NODETAIL', 'FUNCLINK', 'NOEDIT', 'ROWEDIT', 'COLEDIT', 'NOINSERT', 'ROWDETAIL', 'COLDETAIL', 'NOUPDATE', 'V_COLSDETAIL', 'NOPRINT',
		'V_COLSEDIT', 'BROWSESEARCH', 'HELP', 'DESCRIPTION', 'FLAGS');
}
function mcp_dev_flagmap() {
	return array('required' => 'CANBENULL', 'searchable' => 'SEARCHABLE', 'in_list' => 'BROWSABLE', 'editable_in_list' => 'BROWSEDIT',
		'readonly' => 'READONLY', 'hide_in_new' => 'NONEW', 'hide_in_edit' => 'NOEDIT', 'hide_in_detail' => 'NODETAIL',
		'no_insert' => 'NOINSERT', 'no_update' => 'NOUPDATE', 'no_print' => 'NOPRINT', 'filter_in_list' => 'BROWSESEARCH', 'sortable' => 'ORDERBY');
}
function mcp_dev_actionmap() {
	return array('new' => 'menunew', 'edit' => 'menuedit', 'delete' => 'menudelete', 'search' => 'menusearch', 'print' => 'menuprint',
		'report' => 'menureport', 'detail' => 'menudetail', 'browse' => 'menubrowse', 'quick_search' => 'menuminisearch',
		'jump' => 'menujump', 'send' => 'menusend', 'barcode' => 'menubarcode', 'backup' => 'menubackup', 'letters' => 'menubletter');
}

function mcp_dev_tool_defs() {
	$module = array('type' => array('integer', 'string'), 'description' => 'Módulo: idmod o "directorio/fichero".');
	$col = array('type' => 'object', 'required' => array('name', 'type'), 'additionalProperties' => false, 'properties' => array(
		'name' => array('type' => 'string'),
		'type' => array('type' => 'string', 'enum' => array('int', 'bigint', 'smallint', 'tinyint', 'decimal', 'varchar', 'char', 'text', 'mediumtext', 'date', 'datetime', 'time')),
		'length' => array('type' => 'integer', 'description' => 'varchar/char: longitud; decimal: precisión total.'),
		'scale' => array('type' => 'integer', 'description' => 'decimal: decimales.'),
		'nullable' => array('type' => 'boolean', 'description' => 'Por defecto true.'),
		'default' => array('type' => array('string', 'number', 'boolean', 'null')),
		'primary' => array('type' => 'boolean'), 'auto_increment' => array('type' => 'boolean'),
		'comment' => array('type' => 'string')));
	$opt = array('type' => 'object', 'required' => array('value', 'label'), 'additionalProperties' => false,
		'properties' => array('value' => array('type' => array('string', 'number')), 'label' => array('type' => 'string')));
	$flags = array();
	foreach (array_keys(mcp_dev_flagmap()) as $k) $flags[$k] = array('type' => 'boolean');
	$field = array('type' => 'object', 'additionalProperties' => false, 'properties' => array_merge(array(
		'title' => array('type' => 'string'), 'help' => array('type' => 'string'),
		'tab' => array('type' => 'string', 'description' => 'Solapa (pestaña) en la que sale el campo.'),
		'widget' => array('type' => 'string', 'enum' => mcp_dev_widgets(), 'description' => 'Tipo de entrada (dtype) de RAD: stand=texto, num, text=área de texto, plist/plistm/rlist=lista fija (options), plistdb/plistdbm/rlistdb/checkboxdbm=lista de otra tabla (list); popupdb=ventana de búsqueda, bpopupdb=texto + botón de búsqueda, fpopupdb=caja para la clave + búsqueda, fbpopupdb=caja + botón + ventana (también con list), checkbox, date, datetime, email, http, file, image, hidden.'),
		'options' => array('type' => 'array', 'items' => $opt, 'maxItems' => 100, 'description' => 'Valores de una lista fija (plist, plistm, rlist).'),
		'list' => array('type' => 'object', 'required' => array('table', 'key', 'label'), 'additionalProperties' => false, 'description' => 'Lista de otra tabla (plistdb...).',
			'properties' => array('table' => array('type' => 'string'), 'key' => array('type' => 'string', 'description' => 'Columna(s) clave, separadas por comas; se llaman igual en las dos tablas.'),
				'label' => array('type' => 'string', 'description' => 'Columna(s) que se muestran, separadas por comas.'),
				'filter' => array('type' => 'string', 'description' => "Filtro SQL simple sobre esa tabla, p. ej. activo='1'."),
				'order' => array('type' => 'string'))),
		'default' => array('type' => array('string', 'number'), 'description' => 'Valor por defecto al crear.'),
		'length' => array('type' => 'integer'), 'input_size' => array('type' => 'string', 'description' => 'Ancho del campo; en text, filas x columnas (60x5).'),
		'position' => array('type' => 'integer', 'description' => 'Orden del campo en el formulario (1, 2...).'),
		'link_module' => array('type' => 'string', 'description' => 'Módulo de la entidad relacionada, "directorio/fichero" (enlace desde la ficha).'),
		'remove' => array('type' => 'boolean', 'description' => 'Quitar el campo del módulo (la columna sigue en la tabla).'),
	), $flags));
	$actions = array();
	foreach (array_keys(mcp_dev_actionmap()) as $k) $actions[$k] = array('type' => 'boolean');
	$options = array('type' => 'object', 'additionalProperties' => false, 'properties' => array(
		'title' => array('type' => 'string'), 'rows_per_page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 500),
		'order_by' => array('type' => 'string', 'description' => 'Columnas de orden del listado, p. ej. "fecha DESC, nombre".'),
		'filter' => array('type' => 'string', 'description' => "Filtro general del módulo (WHERE sin la palabra), p. ej. activo='1'. Solo columnas de la tabla, literales y AND/OR/LIKE/IN/IS NULL."),
		'key_fields' => array('type' => 'string', 'description' => 'Campos clave separados por comas.'),
		'columns_edit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 6), 'columns_detail' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 6),
		'start' => array('type' => 'string', 'enum' => array('', 'browse', 'detail', 'searchform', 'print', 'new'), 'description' => 'Pantalla inicial (vacío = listado).'),
		'actions' => array('type' => 'object', 'additionalProperties' => false, 'properties' => $actions, 'description' => 'Acciones del menú del módulo.')));
	$menu = array('type' => 'object', 'additionalProperties' => false, 'properties' => mcp_dev_menu_schema());
	$w = array('readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false);
	$wd = array('readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false);
	return array(
		array('name' => 'dev_schema', 'title' => 'Generador: tablas y módulos',
			'description' => 'Para diseñar módulos: sin "table" devuelve las tablas disponibles, los perfiles de RAD, los grupos del menú y los módulos generados (con su entrada de menú). Con "table", sus columnas y qué módulos la usan.',
			'inputSchema' => array('type' => 'object', 'additionalProperties' => false, 'properties' => array('table' => array('type' => 'string'))),
			'annotations' => array('readOnlyHint' => true, 'openWorldHint' => false)),
		array('name' => 'dev_create_table', 'title' => 'Generador: crear tabla',
			'description' => 'Crea una tabla nueva (InnoDB) en la base de datos de RAD. Convención: nombre CARPETA_entidad y clave id<Entidad> int auto_increment. No modifica tablas existentes.',
			'inputSchema' => array('type' => 'object', 'required' => array('table', 'columns'), 'additionalProperties' => false, 'properties' => array(
				'table' => array('type' => 'string'), 'columns' => array('type' => 'array', 'items' => $col, 'minItems' => 1, 'maxItems' => 100))), 'annotations' => $w),
		array('name' => 'dev_add_columns', 'title' => 'Generador: añadir columnas',
			'description' => 'Añade columnas a una tabla existente (no borra ni cambia las que hay). Después usa dev_update_module con add_columns para sacarlas en el módulo.',
			'inputSchema' => array('type' => 'object', 'required' => array('table', 'columns'), 'additionalProperties' => false, 'properties' => array(
				'table' => array('type' => 'string'), 'columns' => array('type' => 'array', 'items' => $col, 'minItems' => 1, 'maxItems' => 50))), 'annotations' => $w),
		array('name' => 'dev_get_module', 'title' => 'Generador: ver definición',
			'description' => 'Definición de un módulo generado tal como la tiene el Generador: opciones, campos con todas sus propiedades, columnas de la tabla que aún no están en el módulo y versiones guardadas.',
			'inputSchema' => array('type' => 'object', 'required' => array('module'), 'additionalProperties' => false, 'properties' => array('module' => $module)),
			'annotations' => array('readOnlyHint' => true, 'openWorldHint' => false)),
		array('name' => 'dev_generate_module', 'title' => 'Generador: crear módulo',
			'description' => 'Genera con phpGenRAD un módulo CRUD nuevo sobre una tabla y lo da de alta en el menú. Sin "fields" usa lo que propone el Generador; en "fields" ajusta cada columna. Comprueba al final que el módulo carga.',
			'inputSchema' => array('type' => 'object', 'required' => array('table', 'directory'), 'additionalProperties' => false, 'properties' => array(
				'table' => array('type' => 'string'), 'directory' => array('type' => 'string', 'description' => 'Carpeta en modules/ (nueva o de módulos generados).'),
				'file' => array('type' => 'string', 'description' => 'Nombre del fichero sin .php. Por defecto el de la tabla.'),
				'title' => array('type' => 'string'), 'options' => $options,
				'fields' => array('type' => 'object', 'additionalProperties' => $field, 'description' => '{columna: propiedades}.'),
				'menu' => $menu)), 'annotations' => $w),
		array('name' => 'dev_update_module', 'title' => 'Generador: modificar módulo',
			'description' => 'Modifica un módulo generado y lo vuelve a generar con phpGenRAD. Guarda antes la versión actual; si el módulo nuevo no carga, vuelve solo a la anterior.',
			'inputSchema' => array('type' => 'object', 'required' => array('module'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'options' => $options,
				'fields' => array('type' => 'object', 'additionalProperties' => $field, 'description' => '{campo: cambios}. Solo lo que cambia.'),
				'add_columns' => array('type' => 'object', 'additionalProperties' => $field, 'description' => '{columna: propiedades} de columnas de la tabla que aún no están en el módulo.'),
				'add_subrecords' => array('type' => 'array', 'maxItems' => 10, 'description' => 'Sub-listados (registros hijos) en la ficha.',
					'items' => array('type' => 'object', 'required' => array('module', 'link'), 'additionalProperties' => false, 'properties' => array(
						'module' => array('type' => array('integer', 'string'), 'description' => 'Módulo hijo.'),
						'link' => array('type' => 'string', 'description' => 'Campo(s) de enlace; se llaman igual en las dos tablas, p. ej. idProyecto.'),
						'title' => array('type' => 'string'), 'tab' => array('type' => 'string')))),
				'reason' => array('type' => 'string', 'description' => 'Motivo del cambio (queda en el historial).'))), 'annotations' => $wd),
		array('name' => 'dev_update_menu', 'title' => 'Generador: entrada de menú',
			'description' => 'Cambia cualquier entrada de Administración → Módulos (también grupos y módulos del núcleo): grupo, texto, perfiles, activo, visible, público, portada, bloques, orden, enlace, icono, parámetros, META... Para cambiar directorio o fichero usa update_record sobre admin/modulos.',
			'inputSchema' => array('type' => 'object', 'required' => array('module'), 'additionalProperties' => false,
				'properties' => array_merge(array('module' => array('type' => array('integer', 'string'), 'description' => 'Entrada: idmod (también de un grupo) o "directorio/fichero".')), $menu['properties'])), 'annotations' => $wd),
		array('name' => 'dev_restore_module', 'title' => 'Generador: volver a una versión',
			'description' => 'Vuelve a poner una versión guardada de un módulo (ver versions en dev_get_module). La actual se guarda antes.',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'version'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'version' => array('type' => 'integer'))), 'annotations' => $wd),
	);
}

/* ------------------------------------------------------------- llamadas */

function mcp_dev_job($ctx, $action, $args, $idmod = 0) {
	$r = mcp_worker_call(array('action' => $action, 'idmod' => (int)$idmod, 'args' => $args, 'dev' => true), $ctx);
	if (empty($r['ok'])) throw new McpToolError(isset($r['error']) ? $r['error'] : 'Error desconocido.');
	return $r['result'];
}

function mcp_dev_modrow($dir, $file) {
	$T = mcp_const('_DBT_MODULES', 'modulos');
	return mcp_one("SELECT * FROM `$T` WHERE directorio=? AND fichero=? ORDER BY idmodulo LIMIT 1", 'ss', array($dir, $file));
}
function mcp_dev_admin_modulos() {
	$r = mcp_dev_modrow('admin', 'modulos');
	if (!$r) throw new McpToolError('Este RAD no tiene Administración → Módulos (admin/modulos) en la tabla modulos.');
	return (int)$r['idmodulo'];
}

/* Módulo de un generado: array(dir, file, fila de modulos o null). */
function mcp_dev_resolve($m) {
	$row = null;
	if (is_int($m) || (is_string($m) && ctype_digit($m))) {
		$T = mcp_const('_DBT_MODULES', 'modulos');
		$row = mcp_one("SELECT * FROM `$T` WHERE idmodulo=?", 'i', array((int)$m));
		if (!$row) throw new McpToolError('Módulo no encontrado.');
		$dir = (string)$row['directorio']; $file = (string)$row['fichero'];
	} elseif (is_string($m) && preg_match('#^([A-Za-z0-9_]+)/([A-Za-z0-9_]+)$#', $m, $x)) {
		$dir = $x[1]; $file = $x[2];
		$row = mcp_dev_modrow($dir, $file);
	} else throw new McpToolError('Indica el módulo con su idmod o como "directorio/fichero".');
	if (!mcp_dev_dir_ok($dir) || !mcp_dev_name_ok($file)) throw new McpToolError('Ese módulo está en una carpeta que el generador por MCP no toca.');
	return array($dir, $file, $row);
}

/* ------------------------------------------------- formulario del Generador */

function mcp_dev_find(&$F, $name) {
	$out = array();
	foreach ($F as $i => $e) if ($e[0] === $name) $out[] = $i;
	return $out;
}
function mcp_dev_get(&$F, $name) {
	foreach ($F as $e) if ($e[0] === $name) return in_array($e[2], array('checkbox', 'radio'), true) ? ($e[3] ? $e[4] : null) : $e[1];
	return null;
}
function mcp_dev_set(&$F, $name, $value, $type = 'text') {
	$idx = mcp_dev_find($F, $name);
	if (!$idx) { $F[] = array($name, (string)$value, $type, true, (string)$value); return; }
	foreach ($idx as $i) if (!in_array($F[$i][2], array('checkbox', 'radio'), true)) { $F[$i][1] = (string)$value; $F[$i][4] = (string)$value; }
}
function mcp_dev_check(&$F, $name, $on, $onvalue = 'on') {
	$idx = mcp_dev_find($F, $name);
	if (!$idx) { $F[] = array($name, $on ? $onvalue : null, 'checkbox', (bool)$on, $onvalue); return; }
	foreach ($idx as $i) { $F[$i][3] = (bool)$on; $F[$i][1] = $on ? $F[$i][4] : null; }
}
/* Pares nombre/valor tal como los enviaría el navegador. */
function mcp_dev_pairs($F) {
	$out = array();
	// Enrutado y sesión: los pone el ejecutor.
	$skip = array('PHPSESSID', 'V_dir', 'V_mod', 'V_submod', 'V_idmod', 'headeroff', 'footeroff', 'blocksoff', 'menuoff', 'func', 'subfunc');
	foreach ($F as $e) {
		if (in_array($e[0], $skip, true)) continue;
		// Fila plantilla sin número (NAME, TITLE...): genmod no la usa.
		if (in_array($e[0], mcp_dev_field_bases(), true)) continue;
		if (in_array($e[2], array('checkbox', 'radio'), true)) { if ($e[3]) $out[] = array($e[0], (string)$e[4]); continue; }
		$out[] = array($e[0], (string)$e[1]);
	}
	return $out;
}
/* Índice => nombre de los campos del formulario. */
function mcp_dev_fieldmap($F) {
	$m = array();
	foreach ($F as $e) if (preg_match('/^NAME(\d+)$/', $e[0], $x) && $e[1] !== '') $m[(int)$x[1]] = $e[1];
	return $m;
}
/* Si algún campo va en una solapa, el primero (y los que le siguen sin solapa) van en "Datos", como en los módulos
 * de EDISA: RAD 3 no enseña en la ficha los campos sin solapa cuando el módulo tiene solapas. */
function mcp_dev_fix_tabs(&$F) {
	$map = mcp_dev_fieldmap($F);
	if (!$map) return;
	$any = false;
	foreach ($map as $i => $n) if (trim((string)mcp_dev_get($F, 'OVERLAP'.$i)) !== '') $any = true;
	if (!$any) return;
	$ord = array();
	foreach ($map as $i => $n) { $o = (string)mcp_dev_get($F, 'FIELDORDER'.$i); $ord[$i] = ctype_digit($o) && $o !== '' ? (int)$o * 1000 + $i : 1000000 + $i; }
	asort($ord);
	$first = key($ord);
	if (trim((string)mcp_dev_get($F, 'OVERLAP'.$first)) === '') mcp_dev_set($F, 'OVERLAP'.$first, 'Datos');
}
/* Columnas añadidas sin solapa en un módulo con solapas: a la primera solapa. Si no, heredarían la última
 * (en RAD un campo sin solapa va en la del campo anterior) y acabarían, p. ej., en "Notas". */
function mcp_dev_tabs_for_added(&$F, $added) {
	$map = mcp_dev_fieldmap($F);
	$ord = array();
	foreach ($map as $i => $n) { $o = (string)mcp_dev_get($F, 'FIELDORDER'.$i); $ord[$i] = ctype_digit($o) && $o !== '' ? (int)$o * 1000 + $i : 1000000 + $i; }
	asort($ord);
	$first = '';
	foreach ($ord as $i => $x) { if (in_array($map[$i], $added, true)) continue; $first = trim((string)mcp_dev_get($F, 'OVERLAP'.$i)); break; }
	if ($first === '') return;
	foreach ($map as $i => $n) if (in_array($n, $added, true) && trim((string)mcp_dev_get($F, 'OVERLAP'.$i)) === '') mcp_dev_set($F, 'OVERLAP'.$i, $first);
}
function mcp_dev_maxidx($F) {
	$max = -1;
	foreach ($F as $e) if (preg_match('/^[A-Z_]+?(\d+)$/', $e[0], $x)) $max = max($max, (int)$x[1]);
	return $max;
}

/* Descripción legible de la definición (para dev_get_module y los resultados). */
function mcp_dev_describe_form($F) {
	$o = array('title' => mcp_dev_get($F, 'GEN_title'), 'table' => mcp_dev_get($F, 'tablename'), 'key_fields' => mcp_dev_get($F, 'idnames'),
		'order_by' => mcp_dev_get($F, 'orderby'), 'filter' => mcp_dev_get($F, 'defaultfilter'), 'rows_per_page' => (int)mcp_dev_get($F, 'rows_limit'),
		'columns_edit' => (int)mcp_dev_get($F, 'V_colsedit'), 'columns_detail' => (int)mcp_dev_get($F, 'V_colsdetail'),
		'start' => (string)mcp_dev_get($F, 'defaultfunc'), 'actions' => array());
	foreach (mcp_dev_actionmap() as $k => $n) $o['actions'][$k] = mcp_dev_get($F, $n) !== null;
	$fields = array();
	foreach (mcp_dev_fieldmap($F) as $i => $name) {
		$g = function ($b) use (&$F, $i) { return mcp_dev_get($F, $b.$i); };
		$f = array('name' => $name, 'title' => $g('TITLE'), 'type' => $g('TYPE'), 'widget' => $g('DTYPE'), 'extra' => $g('EXTRA'),
			'default' => $g('VDEFAULT'), 'length' => $g('LENGTH'), 'input_size' => $g('ILENGTH'), 'tab' => $g('OVERLAP'),
			'help' => $g('HELP'), 'position' => $g('FIELDORDER'), 'link_module' => $g('FUNCLINK'));
		foreach (mcp_dev_flagmap() as $k => $b) $f[$k] = $k === 'required' ? $g($b) === null : $g($b) !== null;
		if ($f['widget'] === 'function') { $f['subrecords'] = strpos((string)$f['extra'], 'RAD_subbrowse') === 0; $f['link'] = $f['default']; }
		if ($g('VONFOCUS') . $g('VONCHANGE') . $g('VONBLUR') !== '') $f['has_javascript'] = true;
		$fields[] = $f;
	}
	$o['fields'] = $fields;
	return $o;
}

/* --------------------------------------------------------- validaciones */

function mcp_dev_err($msg) { throw new McpToolError($msg); }

function mcp_dev_text($v, $what, $max = 200) {
	if (is_int($v) || is_float($v)) $v = (string)$v;
	if (!mcp_dev_text_ok($v, $max)) mcp_dev_err("Texto no admitido en $what: sin comillas dobles, \$, \\, `, < ni > (máx. $max caracteres).");
	return $v;
}

/* Columnas de una tabla (vía ejecutor, que vuelve a comprobar el permiso). */
function mcp_dev_columns($ctx, $table, &$cache) {
	if (!isset($cache[$table])) $cache[$table] = mcp_dev_job($ctx, 'dev_schema', array('table' => $table));
	return $cache[$table];
}
function mcp_dev_colnames($sch) { $o = array(); foreach ($sch['columns'] as $c) $o[] = $c['name']; return $o; }

function mcp_dev_idlist($s, $cols, $what) {
	if (!is_string($s) || $s === '') mcp_dev_err("Falta $what.");
	$out = array();
	foreach (explode(',', $s) as $c) {
		$c = trim($c);
		$ok = false;
		foreach ($cols as $x) if (strcasecmp($x, $c) === 0) { $ok = true; $c = $x; }
		if (!$ok) mcp_dev_err("La columna $c no existe ($what).");
		$out[] = $c;
	}
	return implode(',', $out);
}

/* Aplica las propiedades pedidas a un campo $i del formulario. */
function mcp_dev_apply_field(&$F, $i, $name, $props, $ctx, $table, &$cache, $is_new) {
	if (!is_array($props) || ($props && array_values($props) === $props)) mcp_dev_err("Las propiedades de $name deben ser un objeto.");
	$sch = mcp_dev_columns($ctx, $table, $cache);
	if (!empty($props['remove'])) {
		$keys = explode(',', (string)mcp_dev_get($F, 'idnames'));
		if (in_array($name, $keys, true)) mcp_dev_err("No se puede quitar $name: es campo clave.");
		mcp_dev_set($F, 'NAME'.$i, '');
		return;
	}
	foreach ($props as $k => $v) {
		switch ($k) {
			case 'title':
				$tt = mcp_dev_text($v, "título de $name", 120);
				if (substr($tt, 0, 1) === '_') mcp_dev_err("El título de $name no puede empezar por _ (el Generador lo escribiría como código PHP).");
				mcp_dev_set($F, 'TITLE'.$i, $tt); break;
			case 'help': mcp_dev_set($F, 'HELP'.$i, mcp_dev_text($v, "ayuda de $name", 500)); break;
			case 'tab': mcp_dev_set($F, 'OVERLAP'.$i, mcp_dev_text($v, "solapa de $name", 60)); break;
			case 'length':
				if (!is_int($v) || $v < 1 || $v > 65535) mcp_dev_err("length no válido en $name.");
				mcp_dev_set($F, 'LENGTH'.$i, (string)$v); break;
			case 'input_size':
				if (!is_string($v) && !is_int($v)) mcp_dev_err("input_size no válido en $name.");
				if (!preg_match('/^\d{1,4}(x\d{1,3})?$/', (string)$v)) mcp_dev_err("input_size no válido en $name (número o filasxcolumnas).");
				mcp_dev_set($F, 'ILENGTH'.$i, (string)$v); break;
			case 'position':
				if (!is_int($v) || $v < 1 || $v > 500) mcp_dev_err("position no válido en $name.");
				mcp_dev_set($F, 'FIELDORDER'.$i, (string)$v); break;
			case 'default':
				$d = mcp_dev_text($v, "valor por defecto de $name", 255);
				if (substr(ltrim($d), 0, 1) === "'") mcp_dev_err("El valor por defecto de $name no puede empezar por comilla (RAD lo ejecutaría como SQL).");
				mcp_dev_set($F, 'VDEFAULT'.$i, $d); break;
			case 'link_module':
				if (!is_string($v) || !preg_match('#^([A-Za-z0-9_]+)/([A-Za-z0-9_]+)$#', $v, $x) || !mcp_dev_modrow($x[1], $x[2]))
					mcp_dev_err("link_module de $name: el módulo no existe en modulos.");
				mcp_dev_set($F, 'FUNCLINK'.$i, $v); break;
			case 'widget': case 'options': case 'list': case 'remove': break; // abajo
			default:
				$fm = mcp_dev_flagmap();
				if (!isset($fm[$k])) mcp_dev_err("Propiedad desconocida en $name: $k.");
				if (!is_bool($v)) mcp_dev_err("$k debe ser true o false en $name.");
				if ($k === 'required') mcp_dev_check($F, 'CANBENULL'.$i, !$v, 'on');
				elseif ($k === 'sortable') mcp_dev_check($F, 'ORDERBY'.$i, $v, $name);
				else mcp_dev_check($F, $fm[$k].$i, $v, 'on');
		}
	}
	// Tipo de entrada y su lista de valores.
	$widget = isset($props['widget']) ? $props['widget'] : (string)mcp_dev_get($F, 'DTYPE'.$i);
	if (isset($props['widget'])) {
		if (!in_array($widget, mcp_dev_widgets(), true)) mcp_dev_err("widget no admitido en $name.");
		if ($widget === 'auto_increment' && mcp_dev_get($F, 'TYPE'.$i) !== 'auto_increment') mcp_dev_err("$name no es auto_increment en la tabla.");
		mcp_dev_set($F, 'DTYPE'.$i, $widget);
	}
	$static = in_array($widget, array('plist', 'plistm', 'rlist', 'checkbox'), true);
	$dblist = in_array($widget, mcp_dev_dblist_widgets(), true);
	if (isset($props['options'])) {
		if (!$static) mcp_dev_err("options solo vale con widget plist, plistm, rlist o checkbox ($name).");
		$items = array();
		foreach ((array)$props['options'] as $o) {
			if (!is_array($o) || !isset($o['value'], $o['label'])) mcp_dev_err("Cada opción de $name lleva value y label.");
			$val = (string)$o['value'];
			if (!preg_match('/^[A-Za-z0-9_.\- ]{1,40}$/', $val)) mcp_dev_err("Valor de opción no válido en $name: $val (letras, números, espacio, _ . -).");
			$lab = mcp_dev_text($o['label'], "opción de $name", 80);
			if (strpos($lab, ',') !== false || strpos($lab, ':') !== false || strpos($lab, '|') !== false) mcp_dev_err("La etiqueta de una opción no puede llevar , : ni | ($name).");
			$items[] = $val.':'.$lab;
		}
		if ($widget === 'checkbox' && count($items) !== 2) mcp_dev_err("Un checkbox lleva dos opciones: la de no marcado y la de marcado ($name).");
		if (!$items) mcp_dev_err("Faltan opciones en $name.");
		mcp_dev_set($F, 'EXTRA'.$i, $widget === 'checkbox' ? substr($items[0], 0, strpos($items[0], ':')).':'.substr($items[1], 0, strpos($items[1], ':')) : implode(',', $items));
	} elseif (isset($props['list'])) {
		if (!$dblist) mcp_dev_err("list solo vale con widget ".implode(', ', mcp_dev_dblist_widgets())." ($name).");
		$l = $props['list'];
		$t = isset($l['table']) ? (string)$l['table'] : '';
		if (!mcp_dev_ident_ok($t)) mcp_dev_err("Tabla no válida en la lista de $name.");
		$ls = mcp_dev_columns($ctx, $t, $cache);
		$lcols = mcp_dev_colnames($ls);
		$key = mcp_dev_idlist(isset($l['key']) ? $l['key'] : '', $lcols, "clave de la lista de $name");
		$lab = mcp_dev_idlist(isset($l['label']) ? $l['label'] : '', $lcols, "etiqueta de la lista de $name");
		foreach (explode(',', $key.','.$lab) as $c) if (mcp_field_blocked($t, $c)) mcp_dev_err("La columna $t.$c no se puede usar en una lista.");
		$flt = isset($l['filter']) ? (string)$l['filter'] : '';
		if ($flt !== '') {
			if (strpos($flt, ':') !== false) mcp_dev_err("El filtro de la lista de $name no puede llevar ':'.");
			$why = mcp_dev_filter_check($flt, $lcols);
			if ($why !== '') mcp_dev_err("Filtro de la lista de $name: $why.");
		}
		$ord = '';
		if (isset($l['order']) && $l['order'] !== '') {
			$parts = array();
			foreach (explode(',', (string)$l['order']) as $pp) {
				if (!preg_match('/^\s*([A-Za-z0-9_]+)(\s+(ASC|DESC))?\s*$/i', $pp, $x)) mcp_dev_err("Orden de la lista de $name: columnas separadas por comas, con ASC o DESC.");
				$parts[] = mcp_dev_idlist($x[1], $lcols, "orden de la lista de $name").(isset($x[3]) && $x[3] !== '' ? ' '.strtoupper($x[3]) : '');
			}
			$ord = implode(', ', $parts);
		}
		$ex = $t.':'.$key.':'.$lab;
		if ($flt !== '' || $ord !== '') $ex .= ':'.$flt.($ord !== '' ? '::'.$ord : '');
		mcp_dev_set($F, 'EXTRA'.$i, $ex);
	} elseif (isset($props['widget'])) {
		$cur = (string)mcp_dev_get($F, 'EXTRA'.$i);
		if ($static && $widget !== 'checkbox' && $cur === '') mcp_dev_err("Con widget $widget hay que indicar options en $name.");
		if ($dblist && ($cur === '' || substr_count($cur, ':') < 2)) mcp_dev_err("Con widget $widget hay que indicar list en $name.");
		if (!$static && !$dblist && !in_array($widget, array('num'), true)) mcp_dev_set($F, 'EXTRA'.$i, '');
	}
	if ($is_new && !isset($props['title']) && (string)mcp_dev_get($F, 'TITLE'.$i) === '') mcp_dev_set($F, 'TITLE'.$i, ucfirst($name));
}

function mcp_dev_apply_options(&$F, $o, $cols) {
	if (!is_array($o) || ($o && array_values($o) === $o)) mcp_dev_err('options debe ser un objeto.');
	foreach ($o as $k => $v) {
		switch ($k) {
			case 'title': mcp_dev_set($F, 'GEN_title', mcp_dev_text($v, 'el título', 120)); break;
			case 'rows_per_page': if (!is_int($v) || $v < 1 || $v > 500) mcp_dev_err('rows_per_page entre 1 y 500.'); mcp_dev_set($F, 'rows_limit', (string)$v); break;
			case 'columns_edit': case 'columns_detail':
				if (!is_int($v) || $v < 1 || $v > 6) mcp_dev_err("$k entre 1 y 6."); mcp_dev_set($F, $k === 'columns_edit' ? 'V_colsedit' : 'V_colsdetail', (string)$v); break;
			case 'start':
				if (!in_array($v, array('', 'browse', 'detail', 'searchform', 'print', 'new'), true)) mcp_dev_err('start no válido.');
				mcp_dev_set($F, 'defaultfunc', $v, 'select'); break;
			case 'key_fields': mcp_dev_set($F, 'idnames', mcp_dev_idlist($v, $cols, 'los campos clave')); break;
			case 'order_by':
				if (!is_string($v)) mcp_dev_err('order_by no válido.');
				$parts = array();
				foreach (explode(',', $v) as $p) {
					if (!preg_match('/^\s*([A-Za-z0-9_]+)(\s+(ASC|DESC))?\s*$/i', $p, $x)) mcp_dev_err('order_by: columnas separadas por comas, con ASC o DESC.');
					$parts[] = mcp_dev_idlist($x[1], $cols, 'el orden').(isset($x[3]) && $x[3] !== '' ? ' '.strtoupper($x[3]) : '');
				}
				mcp_dev_set($F, 'orderby', implode(', ', $parts)); break;
			case 'filter':
				$why = mcp_dev_filter_check((string)$v, $cols);
				if ($why !== '') mcp_dev_err('Filtro general: '.$why.'.');
				mcp_dev_set($F, 'defaultfilter', trim((string)$v)); break;
			case 'actions':
				if (!is_array($v)) mcp_dev_err('actions debe ser un objeto.');
				$am = mcp_dev_actionmap();
				foreach ($v as $a => $on) {
					if (!isset($am[$a]) || !is_bool($on)) mcp_dev_err("Acción desconocida o no booleana: $a.");
					mcp_dev_check($F, $am[$a], $on, 'x');
				}
				break;
			default: mcp_dev_err("Opción desconocida: $k.");
		}
	}
}

/* Perfiles para la entrada de menú: existen en perfiles. */
function mcp_dev_profiles($list, $ctx) {
	if (!is_array($list) || !$list) mcp_dev_err('profiles: lista de códigos de perfil.');
	$have = array();
	foreach (mcp_all('SELECT perfil FROM `'.mcp_const('_DBT_PROFILES', 'perfiles').'`') as $r) $have[(string)$r['perfil']] = true;
	$out = array();
	foreach ($list as $p) {
		if (!is_string($p) || !isset($have[$p])) mcp_dev_err('Perfil desconocido: '.(is_string($p) ? $p : '?').'.');
		$out[] = $p;
	}
	return array_values(array_unique($out));
}

/* Propiedad de menú => columna de modulos y tipo. Son los campos del formulario de Administración → Módulos. */
function mcp_dev_menumap() {
	return array(
		'group' => array('grupomenu', 'text'), 'label' => array('literalmenu', 'text'),
		'group_english' => array('grupomenu_english', 'text'), 'label_english' => array('literalmenu_english', 'text'),
		'profiles' => array('perfiles', 'profiles'), 'active' => array('activo', 'bool'), 'visible' => array('visible', 'bool'),
		'public' => array('publico', 'bool'), 'home' => array('home', 'bool'),
		'left_block' => array('bloqueizquierdo', 'bool'), 'right_block' => array('bloquederecho', 'bool'),
		'order' => array('orden', 'int'), 'link' => array('enlace', 'text'), 'seo_url' => array('url_seo', 'text'),
		'icon' => array('ico_font_awesome', 'text'), 'notes' => array('observaciones', 'long'),
		'parameters' => array('parametros', 'long'),
		'meta_title' => array('META_title', 'long'), 'meta_description' => array('META_description', 'long'), 'meta_keywords' => array('META_keywords', 'long'),
	);
}
function mcp_dev_menu_schema() {
	$d = array(
		'group' => 'Grupo del menú lateral (ver dev_schema). Vacío = no sale en el menú.',
		'label' => 'Texto en el menú. Por defecto el título.',
		'profiles' => 'Perfiles de RAD que pueden abrirlo (códigos, p. ej. ["sys","usr"]). Por defecto los tuyos. Vacío = sin perfiles (con public, abierto a todos).',
		'public' => 'Público: sin perfiles, cualquiera (también anónimos) puede abrirlo.',
		'home' => 'Se muestra en la portada.', 'left_block' => 'Muestra el bloque izquierdo.', 'right_block' => 'Muestra el bloque derecho.',
		'link' => 'Enlace (URL) en lugar de un fichero.', 'seo_url' => 'URL amigable.', 'icon' => 'Icono Font Awesome, p. ej. fa-truck.',
		'parameters' => 'Parámetros del módulo. Una línea a=1&b=2 crea variables; con varias líneas RAD lo ejecuta como PHP (eval).',
	);
	$p = array();
	foreach (mcp_dev_menumap() as $k => $x) {
		$t = $x[1] === 'bool' ? array('type' => 'boolean') : ($x[1] === 'int' ? array('type' => 'integer', 'minimum' => 0, 'maximum' => 9999)
			: ($x[1] === 'profiles' ? array('type' => 'array', 'items' => array('type' => 'string')) : array('type' => 'string')));
		if (isset($d[$k])) $t['description'] = $d[$k];
		$p[$k] = $t;
	}
	return $p;
}

function mcp_dev_menu_values($m, $ctx, $create) {
	$map = mcp_dev_menumap();
	$v = array();
	foreach ($m as $k => $x) {
		if ($k === 'module') continue;
		if (!isset($map[$k])) mcp_dev_err("Propiedad de menú desconocida: $k.");
		list($col, $type) = $map[$k];
		switch ($type) {
			case 'bool': if (!is_bool($x)) mcp_dev_err("$k: true o false."); $v[$col] = $x ? '1' : '0'; break;
			case 'int': if (!is_int($x) || $x < 0 || $x > 9999) mcp_dev_err("$k entre 0 y 9999."); $v[$col] = (string)$x; break;
			case 'profiles': $v[$col] = $x === array() ? array() : mcp_dev_profiles($x, $ctx); break;
			default:
				if (!is_string($x)) mcp_dev_err("$k debe ser texto.");
				if ($type === 'text' && (mb_strlen($x, 'UTF-8') > 255 || preg_match('/[\x00-\x1f]/', $x))) mcp_dev_err("$k: una línea de hasta 255 caracteres.");
				if ($type === 'long' && strlen($x) > 65535) mcp_dev_err("$k demasiado largo.");
				$v[$col] = $x;
		}
	}
	return $v;
}

/* Fila de cabecera del grupo de menú. RAD solo pinta un grupo si existe su fila (grupomenu sin fichero):
 * si el grupo es nuevo, se crea con el CRUD de Administración → Módulos, con los perfiles del módulo y el bloque izquierdo. */
function mcp_dev_ensure_group($ctx, $group, $dir, $perfiles, $user) {
	if ($group === '') return null;
	$T = mcp_const('_DBT_MODULES', 'modulos');
	$g = mcp_one("SELECT idmodulo FROM `$T` WHERE grupomenu=? AND (fichero='' OR fichero IS NULL) AND (enlace='' OR enlace IS NULL)", 's', array($group));
	if ($g) return array('idmod' => (int)$g['idmodulo'], 'created' => false);
	$vals = array('grupomenu' => $group, 'literalmenu' => '', 'directorio' => $dir, 'fichero' => '', 'activo' => '1', 'visible' => '1',
		'bloqueizquierdo' => '1', 'perfiles' => $perfiles, 'publico' => $perfiles ? '0' : '1', 'observaciones' => 'Grupo creado con el conector MCP por '.$user);
	$c = mcp_worker_call(array('action' => 'create', 'idmod' => mcp_dev_admin_modulos(), 'args' => array('values' => $vals), 'dev' => true), $ctx);
	if (empty($c['ok'])) throw new McpToolError('No se pudo crear la cabecera del grupo de menú: '.(isset($c['error']) ? $c['error'] : 'error'));
	$g = mcp_one("SELECT idmodulo FROM `$T` WHERE grupomenu=? AND (fichero='' OR fichero IS NULL)", 's', array($group));
	return array('idmod' => $g ? (int)$g['idmodulo'] : null, 'created' => true);
}

/* Fila de modulos para el menú: cualquiera (también grupos y módulos del núcleo), por idmod o "directorio/fichero". */
function mcp_dev_menurow($m) {
	$T = mcp_const('_DBT_MODULES', 'modulos');
	if (is_int($m) || (is_string($m) && ctype_digit($m))) $row = mcp_one("SELECT * FROM `$T` WHERE idmodulo=?", 'i', array((int)$m));
	elseif (is_string($m) && preg_match('#^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)$#', $m, $x)) $row = mcp_dev_modrow($x[1], $x[2]);
	else mcp_dev_err('Indica la entrada con su idmod o como "directorio/fichero".');
	if (!$row) mcp_dev_err('Esa entrada no existe en modulos.');
	return $row;
}

/* Prueba de humo: el módulo carga y RAD lo describe. */
function mcp_dev_smoke($ctx, $idmod) {
	try {
		$d = mcp_worker_job($ctx, 'describe', $idmod, array());
		return array('ok' => true, 'fields' => count($d['fields']), 'actions' => $d['actions']);
	} catch (McpToolError $e) {
		return array('ok' => false, 'error' => $e->getMessage());
	}
}

function mcp_dev_history($dir, $file) {
	$o = array();
	foreach (mcp_all('SELECT id, ts, usuario, motivo FROM mcp_devhistory WHERE directorio=? AND fichero=? ORDER BY id DESC LIMIT 50', 'ss', array($dir, $file)) as $r)
		$o[] = array('version' => (int)$r['id'], 'saved_at' => $r['ts'], 'by' => $r['usuario'], 'reason' => $r['motivo']);
	return $o;
}

/* --------------------------------------------------------------- herramientas */

function mcp_dev_tool_run($name, $args, $ctx, &$audit) {
	$allowed = array();
	foreach (mcp_dev_tool_defs() as $t) $allowed[$t['name']] = array_keys((array)$t['inputSchema']['properties']);
	foreach ($args as $k => $v) if (!in_array($k, $allowed[$name], true)) throw new McpToolError('Argumento no admitido: '.$k.'.');
	$cache = array();
	$user = $ctx['usuario'];
	// Para la auditoría: lo pedido, aunque se rechace antes de validarlo.
	$want = isset($args['directory']) && is_string($args['directory']) ? $args['directory'].'/'.(isset($args['file']) && is_string($args['file']) ? $args['file'] : (isset($args['table']) && is_string($args['table']) ? $args['table'] : ''))
		: (isset($args['table']) && is_string($args['table']) ? 'tabla:'.$args['table'] : '');
	if ($want !== '') $audit['module'] = '?'.preg_replace('/[^A-Za-z0-9_.\/:-]/', '_', substr($want, 0, 120));

	switch ($name) {
		case 'dev_schema':
			$t = mcp_arg($args, 'table', 'string', false, '');
			if ($t !== '' && !mcp_dev_ident_ok($t)) mcp_dev_err('Nombre de tabla no válido.');
			return array('data' => mcp_dev_job($ctx, 'dev_schema', $t !== '' ? array('table' => $t) : array()));

		case 'dev_create_table':
		case 'dev_add_columns':
			$t = mcp_arg($args, 'table', 'string', true);
			$audit['module'] = 'tabla:'.$t;
			$r = mcp_dev_job($ctx, 'dev_ddl', array('op' => $name === 'dev_create_table' ? 'create' : 'add', 'table' => $t,
				'columns' => mcp_arg($args, 'columns', 'array', true)));
			$r['table'] = mcp_dev_job($ctx, 'dev_schema', array('table' => $t));
			return array('data' => $r);

		case 'dev_get_module':
			list($dir, $file, $row) = mcp_dev_resolve(mcp_arg($args, 'module', 'module', true));
			$audit['module'] = $dir.'/'.$file;
			$form = mcp_dev_job($ctx, 'gen_form', array('mode' => 'edit', 'dir' => $dir, 'file' => $file));
			$d = mcp_dev_describe_form($form['form']);
			$sch = mcp_dev_columns($ctx, $d['table'], $cache);
			$in = array();
			foreach ($d['fields'] as $f) $in[strtolower($f['name'])] = true;
			$missing = array();
			foreach ($sch['columns'] as $c) if (!isset($in[strtolower($c['name'])])) $missing[] = $c['name'];
			$d['module'] = $dir.'/'.$file;
			$d['columns_not_in_module'] = $missing;
			$d['menu'] = $row ? array('idmod' => (int)$row['idmodulo'], 'group' => mcp_utf8((string)$row['grupomenu']), 'label' => mcp_utf8((string)$row['literalmenu']),
				'active' => $row['activo'] == '1', 'visible' => $row['visible'] == '1',
				'profiles' => array_values(array_filter(explode(',', (string)$row['perfiles'])))) : null;
			$d['versions'] = mcp_dev_history($dir, $file);
			return array('data' => $d);

		case 'dev_generate_module':
			$table = mcp_arg($args, 'table', 'string', true);
			$dir = mcp_arg($args, 'directory', 'string', true);
			$file = mcp_arg($args, 'file', 'string', false, $table);
			if (!mcp_dev_dir_ok($dir)) mcp_dev_err('Carpeta no permitida: '.$dir.' (nombre simple, fuera de las carpetas del núcleo de RAD).');
			if (!mcp_dev_name_ok($file)) mcp_dev_err('Nombre de fichero no válido.');
			if (mcp_dev_table_denied($table)) mcp_dev_err('Sobre la tabla '.$table.' no se generan módulos por MCP.');
			$audit['module'] = $dir.'/'.$file;
			if (mcp_dev_modrow($dir, $file)) mcp_dev_err('Ya hay una entrada en modulos para '.$dir.'/'.$file.'.');
			$sch = mcp_dev_columns($ctx, $table, $cache);
			$cols = mcp_dev_colnames($sch);
			$fields = mcp_arg($args, 'fields', 'object', false, array());
			$menu = mcp_arg($args, 'menu', 'object', false, array());
			$mv = mcp_dev_menu_values($menu, $ctx, true); // valida antes de escribir nada
			$opts = mcp_arg($args, 'options', 'object', false, array());
			$title = mcp_arg($args, 'title', 'string', false, '');

			$form = mcp_dev_job($ctx, 'gen_form', array('mode' => 'new', 'table' => $table, 'dir' => $dir, 'file' => $file));
			$F = $form['form'];
			mcp_dev_set($F, 'prefix', $file);
			mcp_dev_set($F, 'coment', 'Generado con el conector MCP por '.preg_replace('/[^A-Za-z0-9_.@-]/', '', $user).' el '.date('Y-m-d H:i'), 'textarea');
			mcp_dev_set($F, 'GEN_title', $title !== '' ? mcp_dev_text($title, 'el título', 120) : (string)mcp_dev_get($F, 'GEN_title'));
			if ($opts) mcp_dev_apply_options($F, $opts, $cols);
			$map = mcp_dev_fieldmap($F);
			foreach ($fields as $fname => $props) {
				$i = array_search($fname, $map, true);
				if ($i === false) mcp_dev_err("La tabla $table no tiene la columna $fname.");
				mcp_dev_apply_field($F, $i, $fname, $props, $ctx, $table, $cache, true);
			}
			foreach ($map as $i => $fname) if ((string)mcp_dev_get($F, 'TITLE'.$i) === '') mcp_dev_set($F, 'TITLE'.$i, ucfirst($fname));
			mcp_dev_fix_tabs($F);
			$w = mcp_dev_job($ctx, 'gen_write', array('dir' => $dir, 'file' => $file, 'fields' => mcp_dev_pairs($F), 'reason' => 'alta'));

			// Entrada de menú con el CRUD de Administración → Módulos.
			$vals = array_merge(array('directorio' => $dir, 'fichero' => $file, 'grupomenu' => '', 'literalmenu' => (string)mcp_dev_get($F, 'GEN_title'),
				'activo' => '1', 'visible' => '1', 'bloqueizquierdo' => '1', 'perfiles' => array_values(array_filter(explode(',', $ctx['session']['SESSION_profiles']))),
				'publico' => '0', 'observaciones' => 'Creado con el conector MCP por '.$user), $mv);
			if (isset($mv['publico']) && $mv['publico'] === '1' && !isset($mv['perfiles'])) $vals['perfiles'] = array();
			if (!isset($mv['visible']) && $vals['grupomenu'] === '') $vals['visible'] = '0';
			if (!$vals['perfiles'] && $vals['publico'] !== '1') mcp_dev_err('Indica los perfiles (menu.profiles): tu usuario no tiene ninguno.');
			$res = array('module' => $dir.'/'.$file, 'files' => $w['written'], 'definition' => mcp_dev_describe_form($F));
			try {
				$c = mcp_worker_call(array('action' => 'create', 'idmod' => mcp_dev_admin_modulos(), 'args' => array('values' => $vals), 'dev' => true), $ctx);
				if (empty($c['ok'])) throw new McpToolError(isset($c['error']) ? $c['error'] : 'error');
			} catch (McpToolError $e) {
				$res['menu_error'] = 'El módulo se generó pero no se pudo dar de alta en el menú: '.$e->getMessage();
				return array('data' => $res);
			}
			$row = mcp_dev_modrow($dir, $file);
			$res['idmod'] = $row ? (int)$row['idmodulo'] : null;
			$res['menu'] = $vals;
			if ($vals['grupomenu'] !== '' && $vals['visible'] === '1') {
				try { $res['menu_group'] = mcp_dev_ensure_group($ctx, $vals['grupomenu'], $dir, $vals['perfiles'], $user); }
				catch (McpToolError $e) { $res['menu_error'] = $e->getMessage(); }
			}
			$res['check'] = $row ? mcp_dev_smoke($ctx, (int)$row['idmodulo']) : array('ok' => false, 'error' => 'sin entrada en modulos');
			if (!$res['check']['ok'] && $row) {
				mcp_worker_call(array('action' => 'update', 'idmod' => mcp_dev_admin_modulos(), 'args' => array('key' => (int)$row['idmodulo'], 'values' => array('activo' => '0')), 'dev' => true), $ctx);
				$res['menu']['activo'] = '0';
				$res['warning'] = 'El módulo no carga; se ha dejado inactivo. Corrígelo con dev_update_module.';
			}
			$audit['idmod'] = $res['idmod'];
			return array('data' => $res);

		case 'dev_update_module':
			list($dir, $file, $row) = mcp_dev_resolve(mcp_arg($args, 'module', 'module', true));
			$audit['module'] = $dir.'/'.$file;
			$opts = mcp_arg($args, 'options', 'object', false, array());
			$fields = mcp_arg($args, 'fields', 'object', false, array());
			$addc = mcp_arg($args, 'add_columns', 'object', false, array());
			$subs = mcp_arg($args, 'add_subrecords', 'array', false, array());
			$reason = mcp_arg($args, 'reason', 'string', false, '');
			if (!$opts && !$fields && !$addc && !$subs) mcp_dev_err('No hay cambios que hacer.');
			if ($reason !== '') $reason = mcp_dev_text($reason, 'el motivo', 200);

			$form = mcp_dev_job($ctx, 'gen_form', array('mode' => 'edit', 'dir' => $dir, 'file' => $file));
			$F = $form['form'];
			$table = (string)mcp_dev_get($F, 'tablename');
			$cols = mcp_dev_colnames(mcp_dev_columns($ctx, $table, $cache));
			$before = mcp_dev_fieldmap($F);
			$hadtabs = false;
			foreach ($before as $i => $n) if (trim((string)mcp_dev_get($F, 'OVERLAP'.$i)) !== '') $hadtabs = true;
			// Columnas nuevas: las propone genform ("añadir campos de la tabla"); solo se toman esas.
			if ($addc) {
				foreach (array_keys($addc) as $c) {
					if (!in_array($c, $cols, true)) mcp_dev_err("La tabla $table no tiene la columna $c (añádela antes con dev_add_columns).");
					if (in_array($c, $before, true)) mcp_dev_err("$c ya está en el módulo: cámbialo en fields.");
				}
				$f2 = mcp_dev_job($ctx, 'gen_form', array('mode' => 'edit', 'dir' => $dir, 'file' => $file, 'add_columns' => array_keys($addc)));
				$F2 = $f2['form'];
				$m2 = mcp_dev_fieldmap($F2);
				foreach ($m2 as $j => $n) {
					if (!isset($addc[$n])) continue;
					$slot = array_search('', array_diff_key(array_fill(0, mcp_dev_maxidx($F) + 1, ''), mcp_dev_fieldmap($F)), true);
					$i = $slot === false ? mcp_dev_maxidx($F) + 1 : $slot;
					foreach ($F2 as $e) {
						if (!preg_match('/^([A-Z_]+?)'.$j.'$/', $e[0], $x)) continue;
						$nm = $x[1].$i;
						$idx = mcp_dev_find($F, $nm);
						if ($idx) { foreach ($idx as $k) { $F[$k] = $e; $F[$k][0] = $nm; } }
						else { $e[0] = $nm; $F[] = $e; }
					}
					if ($n !== (string)mcp_dev_get($F, 'NAME'.$i)) mcp_dev_err('No se pudo añadir la columna '.$n.'.');
				}
				foreach (array_keys($addc) as $c) if (!in_array($c, mcp_dev_fieldmap($F), true)) mcp_dev_err('El Generador no propuso la columna '.$c.'.');
			}
			if ($opts) mcp_dev_apply_options($F, $opts, $cols);
			$map = mcp_dev_fieldmap($F);
			foreach ($fields as $fname => $props) {
				$i = array_search($fname, $map, true);
				if ($i === false) mcp_dev_err("El módulo no tiene el campo $fname.");
				mcp_dev_apply_field($F, $i, $fname, $props, $ctx, $table, $cache, false);
			}
			foreach ($addc as $fname => $props) {
				$i = array_search($fname, $map, true);
				mcp_dev_apply_field($F, $i, $fname, is_array($props) ? $props : array(), $ctx, $table, $cache, true);
			}
			foreach ($subs as $s) {
				if (!is_array($s) || !isset($s['module'], $s['link'])) mcp_dev_err('Cada sub-listado lleva module y link.');
				$cm = mcp_resolve_module($s['module']);
				if (isset($cm['error'])) mcp_dev_err('Sub-listado: '.$cm['error']);
				list($cd, $cf) = explode('/', $cm['module']);
				// Solo módulos generados fuera del núcleo, y con los campos de enlace en las dos tablas.
				if (!mcp_dev_dir_ok($cd) || !mcp_dev_name_ok($cf)) mcp_dev_err('Sub-listado: solo módulos generados fuera de las carpetas del núcleo de RAD.');
				$cform = mcp_dev_job($ctx, 'gen_form', array('mode' => 'edit', 'dir' => $cd, 'file' => $cf));
				$ctable = (string)mcp_dev_get($cform['form'], 'tablename');
				$link = mcp_dev_idlist((string)$s['link'], $cols, 'el enlace del sub-listado');
				mcp_dev_idlist($link, mcp_dev_colnames(mcp_dev_columns($ctx, $ctable, $cache)), 'el enlace del sub-listado (tabla '.$ctable.')');
				$fname = $cd === $dir ? $cf : $cd.'/'.$cf;
				if (in_array($fname, mcp_dev_fieldmap($F), true)) mcp_dev_err("El sub-listado $fname ya está en el módulo.");
				$used = mcp_dev_fieldmap($F);
				$i = 0; while (isset($used[$i])) $i++;
				foreach (array('FIELDORDER' => '', 'NAME' => $fname, 'TITLE' => isset($s['title']) ? ltrim(mcp_dev_text($s['title'], 'el título del sub-listado', 80), '_') : $cf,
					'LENGTH' => '800', 'ILENGTH' => '600', 'TYPE' => 'function', 'DTYPE' => 'function', 'EXTRA' => 'RAD_subbrowse.php',
					'VDEFAULT' => $link, 'FUNCLINK' => $fname, 'OVERLAP' => isset($s['tab']) ? mcp_dev_text($s['tab'], 'la solapa', 60) : (isset($s['title']) ? (string)$s['title'] : $cf)) as $b => $v)
					mcp_dev_set($F, $b.$i, $v, in_array($b, array('TYPE', 'DTYPE'), true) ? 'select' : 'text');
				mcp_dev_check($F, 'BROWSEDIT'.$i, true, 'on');
			}
			$n = max((int)mcp_dev_get($F, 'numf'), mcp_dev_maxidx($F) + 1);
			mcp_dev_set($F, 'numf', (string)$n);
			if (!$hadtabs) mcp_dev_fix_tabs($F);   // módulos que ya tenían solapas: tal cual
			if ($addc) {
				$notab = array();
				foreach ($addc as $c => $p) if (!is_array($p) || !isset($p['tab'])) $notab[] = $c;
				if ($notab) mcp_dev_tabs_for_added($F, $notab);
			}
			$w = mcp_dev_job($ctx, 'gen_write', array('dir' => $dir, 'file' => $file, 'fields' => mcp_dev_pairs($F), 'reason' => $reason !== '' ? $reason : 'cambio por MCP'));
			$res = array('module' => $dir.'/'.$file, 'files' => $w['written'], 'saved_previous_as' => $w['history_id'], 'definition' => mcp_dev_describe_form($F));
			if ($row && $row['activo'] == '1') {
				$res['check'] = mcp_dev_smoke($ctx, (int)$row['idmodulo']);
				if (!$res['check']['ok'] && $w['history_id']) {
					mcp_dev_job($ctx, 'gen_restore', array('dir' => $dir, 'file' => $file, 'version' => (int)$w['history_id']));
					throw new McpToolError('El módulo modificado no carga ('.$res['check']['error'].'). Se ha vuelto a la versión anterior.');
				}
			}
			return array('data' => $res);

		case 'dev_update_menu':
			$row = mcp_dev_menurow(mcp_arg($args, 'module', 'module', true));
			$dir = (string)$row['directorio']; $file = (string)$row['fichero'];
			$audit['module'] = $dir.'/'.$file; $audit['idmod'] = (int)$row['idmodulo'];
			$vals = mcp_dev_menu_values($args, $ctx, false);
			if (!$vals) mcp_dev_err('No hay cambios que hacer.');
			$r = mcp_worker_call(array('action' => 'update', 'idmod' => mcp_dev_admin_modulos(), 'args' => array('key' => (int)$row['idmodulo'], 'values' => $vals), 'dev' => true), $ctx);
			if (empty($r['ok'])) mcp_dev_err(isset($r['error']) ? $r['error'] : 'No se pudo cambiar la entrada de menú.');
			$out = array('module' => $dir.'/'.$file, 'idmod' => (int)$row['idmodulo'], 'changed' => $vals);
			if (isset($vals['grupomenu']) && $vals['grupomenu'] !== '' && $file !== '') {
				$pf = isset($vals['perfiles']) ? $vals['perfiles'] : array_values(array_filter(explode(',', (string)$row['perfiles'])));
				$out['menu_group'] = mcp_dev_ensure_group($ctx, $vals['grupomenu'], $dir, $pf, $user);
			}
			return array('data' => $out);

		case 'dev_restore_module':
			list($dir, $file, $row) = mcp_dev_resolve(mcp_arg($args, 'module', 'module', true));
			$audit['module'] = $dir.'/'.$file;
			$r = mcp_dev_job($ctx, 'gen_restore', array('dir' => $dir, 'file' => $file, 'version' => mcp_arg($args, 'version', 'int', true)));
			if ($row && $row['activo'] == '1') $r['check'] = mcp_dev_smoke($ctx, (int)$row['idmodulo']);
			return array('data' => $r);
	}
	throw new McpToolError('Herramienta desconocida.');
}
