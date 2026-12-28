<?php
/*
 * Herramientas (tools) y recursos MCP. Cada herramienta valida sus argumentos
 * con lista blanca, resuelve el módulo en la tabla modulos y delega en el
 * ejecutor (worker.php), que es quien aplica los permisos reales de RAD.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }
require_once __DIR__.'/dev.php';
require_once __DIR__.'/files.php';

function mcp_tool_defs() {
	$module = array('type' => array('integer', 'string'),
		'description' => 'Módulo de RAD: idmod (número) o "directorio/fichero", tal como lo devuelve list_modules.');
	$key = array('type' => array('string', 'integer', 'object'),
		'description' => 'Clave del registro: valor simple o, si la clave es compuesta, objeto {campo: valor}.');
	$filters = array('type' => 'array', 'maxItems' => 20, 'description' => 'Filtros, como el buscador de RAD.',
		'items' => array('type' => 'object', 'required' => array('field'), 'additionalProperties' => false, 'properties' => array(
			'field' => array('type' => 'string'),
			'op' => array('type' => 'string', 'enum' => array('=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'BEGIN', 'BETWEEN', 'IS NULL', 'IS NOT NULL'),
				'description' => 'LIKE = contiene (admite * y %), BEGIN = empieza por, BETWEEN usa value y value_to. Por defecto =.'),
			'value' => array('type' => array('string', 'number', 'boolean')),
			'value_to' => array('type' => array('string', 'number')),
		)));
	$values = array('type' => 'object', 'description' => 'Valores {campo: valor}. Fechas AAAA-MM-DD [HH:MM:SS]; listas múltiples como array; casillas true/false.');
	$ro = array('readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false);
	return array(
		array('name' => 'whoami', 'title' => 'Usuario actual',
			'description' => 'Devuelve el usuario de RAD con el que actúa este conector, sus perfiles y los permisos del token.',
			'inputSchema' => array('type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false), 'annotations' => $ro),
		array('name' => 'list_modules', 'title' => 'Módulos de RAD',
			'description' => 'Lista los módulos que el usuario puede abrir (su menú de RAD). kind=crud admite describe_module/search/get_record...; kind=page solo view_module.',
			'inputSchema' => array('type' => 'object', 'additionalProperties' => false, 'properties' => array(
				'include_hidden' => array('type' => 'boolean', 'description' => 'Incluir módulos permitidos que no salen en el menú.'),
				'group' => array('type' => 'string', 'description' => 'Filtrar por grupo de menú.'))), 'annotations' => $ro),
		array('name' => 'describe_module', 'title' => 'Describir módulo',
			'description' => 'Campos (tipo, obligatorio, editable, listas de valores), clave, sub-listados y acciones que el usuario puede hacer en un módulo CRUD. Úsalo antes de buscar o escribir.',
			'inputSchema' => array('type' => 'object', 'required' => array('module'), 'additionalProperties' => false,
				'properties' => array('module' => $module)), 'annotations' => $ro),
		array('name' => 'list_values', 'title' => 'Valores de una lista',
			'description' => 'Valores posibles de un campo con lista (plist, rlist, plistdb, popupdb...): devuelve value (lo que se guarda) y label.',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'field'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'field' => array('type' => 'string'),
				'query' => array('type' => 'string', 'description' => 'Texto a buscar en el valor o la etiqueta.'),
				'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 200))), 'annotations' => $ro),
		array('name' => 'search', 'title' => 'Buscar registros',
			'description' => 'Lista o busca registros de un módulo CRUD con filtros, orden y paginación, con los mismos filtros por defecto y permisos que la web. Los campos *__label traen el texto de las listas.',
			'inputSchema' => array('type' => 'object', 'required' => array('module'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'filters' => $filters,
				'match' => array('type' => 'string', 'enum' => array('all', 'any'), 'description' => 'all = todos los filtros (por defecto), any = cualquiera.'),
				'order_by' => array('type' => 'string'), 'desc' => array('type' => 'boolean'),
				'offset' => array('type' => 'integer', 'minimum' => 0),
				'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => (int)mcp_cfg('max_rows', 200)),
				'fields' => array('type' => 'array', 'items' => array('type' => 'string'), 'description' => 'Columnas a devolver (por defecto las del listado).'))),
			'annotations' => $ro),
		array('name' => 'get_record', 'title' => 'Ver ficha',
			'description' => 'Ficha completa de un registro, con sus sub-listados (registros hijos) si el usuario puede verlos.',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'key'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'key' => $key,
				'include_subrecords' => array('type' => 'boolean', 'description' => 'Por defecto true.'),
				'subrecords_limit' => array('type' => 'integer', 'minimum' => 0, 'maximum' => 50))), 'annotations' => $ro),
		array('name' => 'get_file', 'title' => 'Leer fichero adjunto',
			'description' => 'Lee un fichero adjunto de un registro (campo de tipo fichero o imagen) para que lo veas: las imágenes llegan como imagen; PDF, Word, Excel, PowerPoint, OpenDocument, CSV y texto, como texto; los PDF escaneados, como imágenes de sus páginas. get_record lista los ficheros de cada campo en <campo>__files. Mismos permisos que ver la ficha en la web.',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'key', 'field'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'key' => $key,
				'field' => array('type' => 'string', 'description' => 'Campo de tipo fichero o imagen.'),
				'file' => array('type' => array('integer', 'string'), 'description' => 'Si el campo tiene varios ficheros: su número (1, 2...) o su nombre, como en <campo>__files.'),
				'offset' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Para textos largos: carácter desde el que seguir (next_offset de la llamada anterior).'),
				'pages' => array('type' => 'string', 'description' => 'Solo PDF: páginas que ver como imagen, p. ej. "2" o "1-3" (máximo 5). Útil para planos, tablas o PDF escaneados.'))),
			'annotations' => $ro),
		array('name' => 'put_file', 'title' => 'Subir fichero adjunto',
			'description' => 'Guarda un fichero en un campo de tipo fichero o imagen de un registro, como subirlo en "Editar" de RAD (nombre y carpeta de RAD, hooks y log con tu usuario). El contenido va en uno solo de: text (texto que escribes tú: CSV, Markdown, informes...), base64 (binario; pequeño, el máximo de la petición es '.round((int)mcp_file_cfg('upload_max_bytes', 10485760) / 1048576).' MB) o url (https pública: el servidor la descarga). mode add (por defecto) lo añade a los que ya hay; replace sustituye todos (los anteriores van a la papelera de RAD). Confirma con la persona antes de reemplazar.',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'key', 'field', 'name'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'key' => $key,
				'field' => array('type' => 'string', 'description' => 'Campo de tipo fichero o imagen (en un campo de imagen solo JPEG, PNG, GIF o WebP).'),
				'name' => array('type' => 'string', 'description' => 'Nombre del fichero con su extensión, p. ej. presupuesto.csv.'),
				'text' => array('type' => 'string', 'description' => 'Contenido de texto (se guarda en UTF-8).'),
				'base64' => array('type' => 'string', 'description' => 'Contenido binario en base64.'),
				'url' => array('type' => 'string', 'description' => 'Dirección https pública de la que descargar el fichero.'),
				'mode' => array('type' => 'string', 'enum' => array('add', 'replace')))),
			'annotations' => array('readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true)),
		array('name' => 'remove_file', 'title' => 'Quitar fichero adjunto',
			'description' => 'Quita un fichero de un campo de tipo fichero o imagen, como en "Editar" de RAD (va a la papelera de RAD, files/deleted). Confirma con la persona antes de quitarlo.',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'key', 'field'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'key' => $key,
				'field' => array('type' => 'string'),
				'file' => array('type' => array('integer', 'string'), 'description' => 'Si el campo tiene varios ficheros: su número (1, 2...) o su nombre, como en <campo>__files.'))),
			'annotations' => array('readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false)),
		array('name' => 'create_record', 'title' => 'Crear registro',
			'description' => 'Crea un registro como el formulario "Nuevo" de RAD: aplica valores por defecto, validaciones, hooks y triggers, y queda en el log de RAD con tu usuario.',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'values'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'values' => $values)),
			'annotations' => array('readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false)),
		array('name' => 'update_record', 'title' => 'Modificar registro',
			'description' => 'Modifica campos de un registro como el formulario "Editar" de RAD (los campos que no pases conservan su valor).',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'key', 'values'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'key' => $key, 'values' => $values)),
			'annotations' => array('readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false)),
		array('name' => 'delete_record', 'title' => 'Borrar registro',
			'description' => 'Borra un registro como el botón "Borrar" de RAD (con sus comprobaciones y hooks).',
			'inputSchema' => array('type' => 'object', 'required' => array('module', 'key'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'key' => $key)),
			'annotations' => array('readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false)),
		array('name' => 'export', 'title' => 'Exportar',
			'description' => 'Exporta a CSV (separador ;) los registros de una búsqueda, si el usuario puede imprimir o sacar informes de ese módulo.',
			'inputSchema' => array('type' => 'object', 'required' => array('module'), 'additionalProperties' => false, 'properties' => array(
				'module' => $module, 'filters' => $filters,
				'match' => array('type' => 'string', 'enum' => array('all', 'any')),
				'order_by' => array('type' => 'string'), 'desc' => array('type' => 'boolean'),
				'fields' => array('type' => 'array', 'items' => array('type' => 'string')),
				'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => (int)mcp_cfg('export_max_rows', 5000)))), 'annotations' => $ro),
		array('name' => 'view_module', 'title' => 'Ver página',
			'description' => 'Abre un módulo que no es CRUD (informes, gráficos, páginas propias) tal como sale al pulsarlo en el menú, y devuelve su contenido como texto.',
			'inputSchema' => array('type' => 'object', 'required' => array('module'), 'additionalProperties' => false,
				'properties' => array('module' => $module)), 'annotations' => array('readOnlyHint' => true, 'openWorldHint' => false)),
	);
}

function mcp_write_tools() { return array('create_record', 'update_record', 'delete_record', 'put_file', 'remove_file'); }
function mcp_upload_on() { return mcp_file_cfg('enabled', true) && mcp_file_cfg('upload', true); }

function mcp_tools_list($ctx) {
	$out = array();
	foreach (mcp_tool_defs() as $t) {
		if (in_array($t['name'], mcp_write_tools(), true) && !mcp_can_write($ctx)) continue;
		if ($t['name'] === 'get_file' && !mcp_file_cfg('enabled', true)) continue;
		if (($t['name'] === 'put_file' || $t['name'] === 'remove_file') && !mcp_upload_on()) continue;
		$out[] = $t;
	}
	if (mcp_can_dev($ctx)) foreach (mcp_dev_tool_defs() as $t) $out[] = $t;
	return $out;
}

/* ------------------------------------------------------------ módulos */

function mcp_resolve_module($m) {
	$T = mcp_const('_DBT_MODULES', 'modulos');
	$row = null;
	if (is_int($m) || (is_string($m) && ctype_digit($m))) {
		$row = mcp_one("SELECT idmodulo, directorio, fichero, literalmenu FROM `$T` WHERE idmodulo=?", 'i', array((int)$m));
	} elseif (is_string($m) && preg_match('#^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)$#', $m, $x)) {
		$row = mcp_one("SELECT idmodulo, directorio, fichero, literalmenu FROM `$T` WHERE directorio=? AND fichero=?
			ORDER BY (activo='1') DESC, orden LIMIT 1", 'ss', array($x[1], $x[2]));
	} else {
		return array('error' => 'Indica el módulo con su idmod o como "directorio/fichero".');
	}
	if (!$row || (string)$row['directorio'] === '' || (string)$row['fichero'] === '') return array('error' => 'Módulo no encontrado.');
	if (mcp_module_blocked($row['directorio'], $row['fichero'])) return array('error' => 'Módulo no disponible por MCP.');
	return array('idmod' => (int)$row['idmodulo'], 'module' => $row['directorio'].'/'.$row['fichero']);
}

/* -------------------------------------------------------------- llamada */

class McpToolError extends Exception {}

function mcp_arg($args, $name, $type, $required = false, $default = null) {
	if (!array_key_exists($name, $args) || $args[$name] === null) {
		if ($required) throw new McpToolError('Falta el argumento '.$name.'.');
		return $default;
	}
	$v = $args[$name];
	$ok = true;
	switch ($type) {
		case 'bool': $ok = is_bool($v); break;
		case 'int': if (is_string($v) && ctype_digit($v)) $v = (int)$v; $ok = is_int($v); break;
		case 'string': $ok = is_string($v); break;
		case 'array': $ok = is_array($v) && array_values($v) === $v; break;
		case 'object': $ok = is_array($v) && ($v === array() || array_values($v) !== $v); break;
		case 'module': $ok = is_int($v) || is_string($v); break;
		case 'key': $ok = is_int($v) || is_string($v) || (is_array($v) && $v && array_values($v) !== $v); break;
	}
	if (!$ok) throw new McpToolError('Argumento no válido: '.$name.'.');
	return $v;
}

/* Ejecuta una herramienta. Devuelve array('data'=>..., 'text'=>?) o lanza McpToolError. */
function mcp_tool_run($name, $args, $ctx, &$audit) {
	if (!is_array($args)) $args = array();
	if (in_array($name, mcp_dev_tools(), true)) {
		if (!mcp_cfg('dev_enabled')) throw new McpToolError('El generador por MCP está desactivado en este RAD.');
		if (!mcp_can_dev($ctx)) throw new McpToolError('Este token no tiene permiso para crear o modificar módulos (rad.dev).');
		return mcp_dev_tool_run($name, $args, $ctx, $audit);
	}
	$allowed = array();
	foreach (mcp_tool_defs() as $t) $allowed[$t['name']] = array_keys((array)$t['inputSchema']['properties']);
	if (!isset($allowed[$name])) throw new McpToolError('Herramienta desconocida: '.$name.'.');
	if (!is_array($args)) $args = array();
	foreach ($args as $k => $v) if (!in_array($k, $allowed[$name], true)) throw new McpToolError('Argumento no admitido: '.$k.'.');
	// Para la auditoría: el módulo pedido, aunque la llamada se rechace antes de resolverlo.
	if (isset($args['module']) && (is_int($args['module']) || (is_string($args['module']) && preg_match('#^[A-Za-z0-9_./-]{1,80}$#', $args['module']))))
		$audit['module'] = '?'.$args['module'];
	if (in_array($name, mcp_write_tools(), true) && !mcp_can_write($ctx)) throw new McpToolError('Este token es de solo lectura.');

	if ($name === 'whoami') {
		$s = $ctx['session'];
		return array('data' => array('usuario' => $ctx['usuario'], 'nombre' => $ctx['nombre'],
			'perfiles' => array_values(array_filter(explode(',', $s['SESSION_profiles']))), 'admin' => $ctx['admin'],
			'token' => array('tipo' => $ctx['kind'] === 'pat' ? 'personal' : 'oauth', 'scope' => $ctx['scope'], 'caduca' => $ctx['expires_at']),
			'rad' => mcp_public_base()));
	}
	if ($name === 'list_modules') {
		$r = mcp_worker_job($ctx, 'menu', 0, array('include_hidden' => (bool)mcp_arg($args, 'include_hidden', 'bool', false, false)));
		$g = mcp_arg($args, 'group', 'string', false, '');
		if ($g !== '') $r['modules'] = array_values(array_filter($r['modules'], function ($m) use ($g) { return strcasecmp($m['group'], $g) === 0; }));
		return array('data' => $r);
	}

	$mod = mcp_resolve_module(mcp_arg($args, 'module', 'module', true));
	if (isset($mod['error'])) throw new McpToolError($mod['error']);
	$audit['idmod'] = $mod['idmod']; $audit['module'] = $mod['module'];

	switch ($name) {
		case 'describe_module':
			return array('data' => mcp_worker_job($ctx, 'describe', $mod['idmod'], array()));
		case 'list_values':
			return array('data' => mcp_worker_job($ctx, 'list_values', $mod['idmod'], array(
				'field' => mcp_arg($args, 'field', 'string', true), 'query' => mcp_arg($args, 'query', 'string', false, ''),
				'limit' => mcp_arg($args, 'limit', 'int', false, 50))));
		case 'search':
		case 'export':
			$a = array('filters' => mcp_arg($args, 'filters', 'array', false, array()), 'match' => mcp_arg($args, 'match', 'string', false, 'all'),
				'order_by' => mcp_arg($args, 'order_by', 'string', false, ''), 'desc' => mcp_arg($args, 'desc', 'bool', false, false),
				'fields' => mcp_arg($args, 'fields', 'array', false, array()), 'limit' => mcp_arg($args, 'limit', 'int', false, null));
			if ($name === 'search') $a['offset'] = mcp_arg($args, 'offset', 'int', false, 0);
			$r = mcp_worker_job($ctx, $name === 'search' ? 'search' : 'export', $mod['idmod'], $a);
			if ($name === 'export') {
				$csv = mcp_rows_csv($r['columns'], $r['rows']);
				return array('data' => array('total' => $r['total'], 'returned' => $r['returned'], 'columns' => $r['columns'], 'format' => 'csv'),
					'text' => $csv);
			}
			return array('data' => $r);
		case 'get_record':
			$r = mcp_worker_job($ctx, 'get', $mod['idmod'], array('key' => mcp_arg($args, 'key', 'key', true)));
			$inc = mcp_arg($args, 'include_subrecords', 'bool', false, true);
			$lim = max(0, min(50, (int)mcp_arg($args, 'subrecords_limit', 'int', false, (int)mcp_cfg('subrecords_rows', 10))));
			foreach ($r['subrecords'] as $i => $s) {
				unset($r['subrecords'][$i]['blocked']);
				if (!$inc || $lim === 0) continue;
				if ($s['blocked'] || !$s['idmod']) { $r['subrecords'][$i]['error'] = 'Sub-listado no disponible por MCP.'; continue; }
				if ($s['value'] === null || $s['value'] === '' || !mcp_key_ok($s['value']) || !mcp_is_ident($s['child_field'])) continue;
				try {
					$c = mcp_worker_job($ctx, 'search', $s['idmod'], array('link' => array('field' => $s['child_field'], 'value' => (string)$s['value']), 'limit' => $lim));
					$r['subrecords'][$i]['total'] = $c['total'];
					$r['subrecords'][$i]['rows'] = $c['rows'];
				} catch (McpToolError $e) {
					$r['subrecords'][$i]['error'] = $e->getMessage();
				}
			}
			return array('data' => $r);
		case 'get_file':
			if (!mcp_file_cfg('enabled', true)) throw new McpToolError('La lectura de ficheros por MCP está desactivada en este RAD.');
			$f = mcp_worker_job($ctx, 'file', $mod['idmod'], array('key' => mcp_arg($args, 'key', 'key', true),
				'field' => mcp_arg($args, 'field', 'string', true), 'file' => isset($args['file']) && (is_int($args['file']) || is_string($args['file'])) ? $args['file'] : null));
			$audit['message'] = mb_substr($f['field'].': '.$f['name'], 0, 200, 'UTF-8');
			$o = mcp_arg($args, 'offset', 'int', false, 0);
			$pg = mcp_arg($args, 'pages', 'string', false, '');
			if (!preg_match('/^[0-9,\- ]{0,40}$/', $pg)) throw new McpToolError('pages no válido: usa por ejemplo "2", "1-3" o "1,4".');
			return mcp_file_result($f, array('offset' => $o, 'pages' => $pg));
		case 'put_file':
			if (!mcp_upload_on()) throw new McpToolError('La subida de ficheros por MCP está desactivada en este RAD.');
			$fld = mcp_arg($args, 'field', 'string', true);
			$nm = mcp_file_upload_name(isset($args['name']) ? $args['name'] : null);
			$mode = mcp_arg($args, 'mode', 'string', false, 'add');
			if ($mode !== 'add' && $mode !== 'replace') throw new McpToolError('mode tiene que ser add o replace.');
			$key = mcp_arg($args, 'key', 'key', true);
			list($tmp, $size, $src) = mcp_file_upload_tmp($args);
			try {
				$r = mcp_worker_job($ctx, 'putfile', $mod['idmod'], array('key' => $key, 'field' => $fld, 'name' => $nm, 'mode' => $mode, 'tmp' => $tmp));
			} finally { @unlink($tmp); }
			$audit['message'] = mb_substr($fld.': +'.$r['file_name'].' ('.$src.', '.$size.' B'.($mode === 'replace' ? ', replace' : '').')', 0, 200, 'UTF-8');
			$r['size'] = $size;
			unset($r['record']);
			return array('data' => $r);
		case 'remove_file':
			if (!mcp_upload_on()) throw new McpToolError('La subida de ficheros por MCP está desactivada en este RAD.');
			$fld = mcp_arg($args, 'field', 'string', true);
			$r = mcp_worker_job($ctx, 'rmfile', $mod['idmod'], array('key' => mcp_arg($args, 'key', 'key', true), 'field' => $fld,
				'file' => isset($args['file']) && (is_int($args['file']) || is_string($args['file'])) ? $args['file'] : null));
			$audit['message'] = mb_substr($fld.': -'.$r['file_name'], 0, 200, 'UTF-8');
			unset($r['record']);
			return array('data' => $r);
		case 'create_record':
			return array('data' => mcp_worker_job($ctx, 'create', $mod['idmod'], array('values' => mcp_arg($args, 'values', 'object', true))));
		case 'update_record':
			return array('data' => mcp_worker_job($ctx, 'update', $mod['idmod'], array('key' => mcp_arg($args, 'key', 'key', true),
				'values' => mcp_arg($args, 'values', 'object', true))));
		case 'delete_record':
			return array('data' => mcp_worker_job($ctx, 'delete', $mod['idmod'], array('key' => mcp_arg($args, 'key', 'key', true))));
		case 'view_module':
			$r = mcp_worker_job($ctx, 'view', $mod['idmod'], array());
			return array('data' => array('module' => $mod['module'], 'chars' => mb_strlen($r['text'], 'UTF-8')), 'text' => $r['text']);
	}
	throw new McpToolError('Herramienta desconocida.');
}

function mcp_worker_job($ctx, $action, $idmod, $args) {
	$r = mcp_worker_call(array('action' => $action, 'idmod' => (int)$idmod, 'args' => $args), $ctx);
	if (empty($r['ok'])) throw new McpToolError(isset($r['error']) ? $r['error'] : 'Error desconocido.');
	return $r['result'];
}

function mcp_rows_csv($cols, $rows) {
	$fh = fopen('php://temp', 'w+');
	$head = array();
	foreach ($cols as $c) $head[] = $c;
	fputcsv($fh, $head, ';');
	foreach ($rows as $r) {
		$line = array();
		foreach ($cols as $c) $line[] = isset($r[$c.'__label']) ? $r[$c.'__label'] : (isset($r[$c]) ? $r[$c] : '');
		fputcsv($fh, $line, ';');
	}
	rewind($fh);
	$s = stream_get_contents($fh);
	fclose($fh);
	return $s;
}

/* ------------------------------------------------------------- recursos */

function mcp_resources_list($ctx) {
	$res = array(array('uri' => 'rad://modules', 'name' => 'modules', 'title' => 'Módulos de RAD del usuario',
		'mimeType' => 'application/json', 'description' => 'Menú de RAD del usuario (list_modules).'));
	try {
		$m = mcp_worker_job($ctx, 'menu', 0, array('include_hidden' => false));
		foreach (array_slice($m['modules'], 0, 200) as $x) {
			if ($x['kind'] !== 'crud') continue;
			$res[] = array('uri' => 'rad://module/'.$x['idmod'], 'name' => $x['module'], 'title' => trim($x['group'].' › '.$x['title'], ' ›'),
				'mimeType' => 'application/json', 'description' => 'Descripción del módulo '.$x['module'].' (describe_module).');
		}
	} catch (McpToolError $e) { }
	return $res;
}

function mcp_resource_read($uri, $ctx, &$audit) {
	if ($uri === 'rad://modules') return mcp_worker_job($ctx, 'menu', 0, array('include_hidden' => false));
	if (preg_match('#^rad://module/(\d+)$#', $uri, $x)) {
		$mod = mcp_resolve_module((int)$x[1]);
		if (isset($mod['error'])) throw new McpToolError($mod['error']);
		$audit['idmod'] = $mod['idmod']; $audit['module'] = $mod['module'];
		return mcp_worker_job($ctx, 'describe', $mod['idmod'], array());
	}
	throw new McpToolError('Recurso desconocido.');
}
