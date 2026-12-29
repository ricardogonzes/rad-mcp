<?php
/*
 * Generador por MCP: validaciones comunes a mcp.php y worker.php.
 *
 * phpGenRAD escribe los valores del formulario dentro de cadenas PHP entre
 * comillas dobles sin escaparlos ("$title", y en los campos solo cambia " por \"),
 * y RAD evalúa como PHP un vdefault que empiece por ` (evalVar). Por eso aquí
 * todo valor que vaya al generador pasa por una lista blanca: sin " $ \ ` < >
 * ni caracteres de control, filtros SQL con una gramática mínima y listas en
 * formato estructurado. Lo que no viene del cliente (rutas de motor, tema...)
 * se reenvía tal como lo pinta el propio generador.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

function mcp_dev_ident_ok($s) { return is_string($s) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $s); }
function mcp_dev_name_ok($s) { return is_string($s) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,48}$/', $s); }

function mcp_dev_dir_ok($dir) {
	if (!mcp_dev_name_ok($dir)) return false;
	foreach ((array)mcp_cfg('dev_denied_dirs', array()) as $d) if (strcasecmp($d, $dir) === 0) return false;
	return true;
}

function mcp_dev_match($list, $t) {
	foreach ((array)$list as $p) if (fnmatch(strtolower($p), strtolower($t))) return true;
	return false;
}
function mcp_dev_table_denied($t) { return !mcp_dev_ident_ok($t) || mcp_dev_match(mcp_cfg('dev_denied_tables', array()), $t); }
function mcp_dev_table_noalter($t) { return mcp_dev_table_denied($t) || mcp_dev_match(mcp_cfg('dev_noalter_tables', array()), $t); }

/* Texto que acaba dentro de una cadena PHP del módulo generado y en el HTML de RAD. */
function mcp_dev_text_ok($s, $max = 200) {
	if (!is_string($s) || mb_strlen($s, 'UTF-8') > $max || !mb_check_encoding($s, 'UTF-8')) return false;
	return !preg_match('/["$\\\\`<>\x00-\x1f\x7f]/', $s);
}

/* Valor reenviado al generador tal como lo pintó genform (no viene del cliente). */
function mcp_dev_passthru_ok($name, $v) {
	if (!is_string($v) || strlen($v) > 20000) return false;
	if (strpos($v, '$') !== false || strpos($v, '\\') !== false || strpos($v, '`') !== false || strpos($v, '<?') !== false || strpos($v, '?>') !== false) return false;
	if ($name === 'coment' || $name === 'DESCRIPTION' || preg_match('/^DESCRIPTION\d+$/', $name)) return true;
	if (preg_match('/[\x00-\x08\x0a-\x1f]/', $v)) return false;
	// phpGenRAD (2.x genmod y 3.x RAD_escribeModulo) escribe sin comillas, como código PHP, un título de campo que empieza por "_"
	// (pensado para constantes de idioma): solo se deja pasar un nombre de constante.
	if (preg_match('/^TITLE\d+$/', $name) && substr($v, 0, 1) === '_' && !preg_match('/^_[A-Za-z0-9_]{1,60}$/', $v)) return false;
	// Los campos por línea los escapa genmod (" -> \"); los de módulo no.
	if (!preg_match('/^[A-Z_]+\d+$/', $name) && strpos($v, '"') !== false) return false;
	return true;
}

/*
 * Filtro SQL (filtro general del módulo o de una lista de BD) con una gramática
 * mínima: columnas conocidas, literales '...' sin comillas ni barras, números,
 * comparadores, AND/OR/NOT, IS [NOT] NULL, LIKE, IN (...), BETWEEN y paréntesis.
 * Nada de funciones, subconsultas, comentarios ni ';'. Devuelve '' o el motivo.
 */
function mcp_dev_filter_check($sql, $columns) {
	if (!is_string($sql) || strlen($sql) > 500) return 'filtro demasiado largo';
	if (trim($sql) === '') return '';
	if (preg_match('/["$\\\\`;#\x00-\x1f]|--|\/\*/', $sql)) return 'el filtro tiene caracteres no admitidos';
	$cols = array();
	foreach ($columns as $c) $cols[strtolower($c)] = true;
	$kw = array('and', 'or', 'not', 'is', 'null', 'like', 'in', 'between', 'true', 'false');
	$depth = 0; $pos = 0; $n = strlen($sql); $prev = '';
	while ($pos < $n) {
		$rest = substr($sql, $pos);
		if (preg_match('/^\s+/', $rest, $m)) { $pos += strlen($m[0]); continue; }
		if (preg_match("/^'[^'\\\\]*'/", $rest, $m)) { $prev = 'lit'; $pos += strlen($m[0]); continue; }
		if (preg_match('/^-?\d+(\.\d+)?/', $rest, $m)) { $prev = 'lit'; $pos += strlen($m[0]); continue; }
		if (preg_match('/^(<=|>=|<>|!=|=|<|>|,)/', $rest, $m)) { $prev = 'op'; $pos += strlen($m[0]); continue; }
		if ($rest[0] === '(') { $depth++; $prev = '('; $pos++; continue; }
		if ($rest[0] === ')') { if (--$depth < 0) return 'paréntesis sin abrir'; $prev = ')'; $pos++; continue; }
		if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(\.[A-Za-z_][A-Za-z0-9_]*)?/', $rest, $m)) {
			$w = strtolower($m[0]);
			$col = isset($m[2]) && $m[2] !== '' ? strtolower(substr($m[2], 1)) : $w;
			if (in_array($w, $kw, true)) { $prev = $w; $pos += strlen($m[0]); continue; }
			if (!isset($cols[$col])) return 'columna desconocida en el filtro: '.$m[0];
			if (preg_match('/^\s*\(/', substr($sql, $pos + strlen($m[0])))) return 'no se admiten funciones en el filtro';
			$prev = 'col'; $pos += strlen($m[0]); continue;
		}
		return 'el filtro tiene un elemento no admitido cerca de: '.substr($rest, 0, 15);
	}
	return $depth === 0 ? '' : 'paréntesis sin cerrar';
}

/* Ruta absoluta de los ficheros de un módulo generado. */
function mcp_dev_paths($dir, $file) {
	$base = MCP_DOCROOT.'/modules/'.$dir.'/'.$file;
	return array('prj' => $base.'.prj.php', 'php' => $base.'.php');
}

/* ------------------------------------------------------------ DDL (tablas) */

/*
 * Construye CREATE TABLE / ALTER TABLE ADD a partir de una especificación
 * estructurada. $esc escapa literales (mysqli_real_escape_string de la conexión
 * de RAD). Devuelve array('sql'=>..., 'error'=>'').
 */
function mcp_dev_column_sql($c, $esc, $create) {
	if (!is_array($c)) return array('error' => 'Cada columna debe ser un objeto.');
	$name = isset($c['name']) ? $c['name'] : '';
	if (!mcp_dev_ident_ok($name)) return array('error' => 'Nombre de columna no válido: '.(is_string($name) ? $name : '?').' (letras, números y _; empieza por letra).');
	$type = isset($c['type']) ? strtolower((string)$c['type']) : '';
	$len = isset($c['length']) ? $c['length'] : null;
	$scale = isset($c['scale']) ? $c['scale'] : null;
	$int = function ($v, $min, $max) { return (is_int($v) || (is_string($v) && ctype_digit($v))) && (int)$v >= $min && (int)$v <= $max; };
	switch ($type) {
		case 'int': case 'bigint': case 'tinyint': case 'smallint': $sqlt = strtoupper($type); $num = true; break;
		case 'decimal':
			$p = $len === null ? 12 : $len; $s = $scale === null ? 2 : $scale;
			if (!$int($p, 1, 30) || !$int($s, 0, 10) || (int)$s > (int)$p) return array('error' => "Precisión no válida en $name (length 1-30, scale 0-10).");
			$sqlt = 'DECIMAL('.(int)$p.','.(int)$s.')'; $num = true; break;
		case 'varchar': case 'char':
			$l = $len === null ? ($type === 'char' ? 1 : 255) : $len;
			if (!$int($l, 1, $type === 'char' ? 255 : 2000)) return array('error' => "Longitud no válida en $name.");
			$sqlt = strtoupper($type).'('.(int)$l.')'; $num = false; break;
		case 'text': case 'mediumtext': case 'date': case 'datetime': case 'time':
			$sqlt = strtoupper($type); $num = false; break;
		default:
			return array('error' => "Tipo no admitido en $name: usa int, bigint, smallint, tinyint, decimal, varchar, char, text, mediumtext, date, datetime o time.");
	}
	$null = !isset($c['nullable']) || $c['nullable'] === true;
	$auto = !empty($c['auto_increment']);
	if ($auto && !in_array($type, array('int', 'bigint'), true)) return array('error' => "auto_increment solo en int o bigint ($name).");
	if ($auto && !$create) return array('error' => 'No se pueden añadir columnas auto_increment a una tabla existente.');
	$sql = '`'.$name.'` '.$sqlt.($auto ? ' NOT NULL AUTO_INCREMENT' : ($null ? ' NULL' : ' NOT NULL'));
	if (array_key_exists('default', $c) && $c['default'] !== null && !$auto) {
		$d = $c['default'];
		if (in_array($type, array('text', 'mediumtext'), true)) return array('error' => "Las columnas text no llevan valor por defecto ($name).");
		if (is_bool($d)) $d = $d ? '1' : '0';
		if (!is_scalar($d)) return array('error' => "Valor por defecto no válido en $name.");
		$d = (string)$d;
		if ($num) {
			if (!preg_match('/^-?\d+(\.\d+)?$/', $d)) return array('error' => "El valor por defecto de $name tiene que ser un número.");
			$sql .= ' DEFAULT '.$d;
		} else {
			if ($type === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return array('error' => "Fecha por defecto no válida en $name (AAAA-MM-DD).");
			if ($type === 'datetime' && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $d)) return array('error' => "Fecha y hora por defecto no válida en $name.");
			if ($type === 'time' && !preg_match('/^\d{2}:\d{2}:\d{2}$/', $d)) return array('error' => "Hora por defecto no válida en $name.");
			if (preg_match('/[\x00-\x1f\\\\]/', $d) || mb_strlen($d, 'UTF-8') > 255) return array('error' => "Valor por defecto no válido en $name.");
			$sql .= " DEFAULT '".$esc($d)."'";
		}
	}
	if (isset($c['comment']) && $c['comment'] !== '') {
		if (!mcp_dev_text_ok($c['comment'], 200)) return array('error' => "Comentario no válido en $name.");
		$sql .= " COMMENT '".$esc($c['comment'])."'";
	}
	return array('sql' => $sql, 'error' => '', 'name' => $name, 'primary' => !empty($c['primary']) || $auto);
}

function mcp_dev_build_ddl($op, $table, $columns, $esc) {
	if (!mcp_dev_ident_ok($table)) return array('error' => 'Nombre de tabla no válido (letras, números y _; empieza por letra).');
	if (!is_array($columns) || !$columns || count($columns) > 100) return array('error' => 'Indica entre 1 y 100 columnas.');
	$defs = array(); $pk = array(); $seen = array();
	foreach ($columns as $c) {
		$r = mcp_dev_column_sql($c, $esc, $op === 'create');
		if ($r['error'] !== '') return $r;
		if (isset($seen[strtolower($r['name'])])) return array('error' => 'Columna repetida: '.$r['name']);
		$seen[strtolower($r['name'])] = true;
		$defs[] = $r['sql'];
		if ($r['primary']) $pk[] = '`'.$r['name'].'`';
	}
	if ($op === 'create') {
		if (!$pk) return array('error' => 'La tabla necesita clave primaria: marca una columna con primary (o auto_increment).');
		$defs[] = 'PRIMARY KEY ('.implode(', ', $pk).')';
		return array('error' => '', 'sql' => 'CREATE TABLE `'.$table."` (\n  ".implode(",\n  ", $defs)."\n) ENGINE=InnoDB");
	}
	if ($pk) return array('error' => 'No se puede cambiar la clave primaria de una tabla existente.');
	$adds = array();
	foreach ($defs as $d) $adds[] = 'ADD COLUMN '.$d;
	return array('error' => '', 'sql' => 'ALTER TABLE `'.$table.'` '.implode(', ', $adds));
}

/* Widgets que buscan en otra tabla (EXTRA = tabla:clave:literal[:filtro::orden]). Los usan dev.php y el generador de RAD 3. */
function mcp_dev_dblist_widgets() {
	return array('plistdb', 'plistdbm', 'rlistdb', 'popupdb', 'bpopupdb', 'fpopupdb', 'fbpopupdb', 'checkboxdbm');
}
