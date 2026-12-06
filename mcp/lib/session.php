<?php
/*
 * Sesión RAD de un usuario, construida igual que login() de
 * modules/coremods/usercontrol.php pero sin contraseña: el usuario ya se
 * autenticó en la web de RAD al crear el token o al autorizar el cliente OAuth.
 *
 * Se repiten las comprobaciones de login() que no dependen de la clave:
 * activo (que también cubre el bloqueo por fallos, porque RAD bloquea poniendo
 * activo=0), fecha de caducidad, cambio de clave obligatorio, IPpermitidas e
 * IPdenegadas. Las variables de sesión resultantes son las mismas que deja
 * login(): SESSION_admin, SESSION_user, SESSION_name, SESSION_profiles,
 * SESSION_idmods, SESSION_lang, SESSION_theme, SESSION_U_<columna>...
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

function mcp_const($name, $default) {
	return defined($name) ? constant($name) : $default;
}

function mcp_user_row_by_id($idusuario) {
	$t = mcp_const('_DBT_USERS', 'usuarios');
	$id = mcp_const('_DBF_U_IDUSER', 'idusuario');
	return mcp_one("SELECT * FROM `$t` WHERE `$id`=?", 'i', array((int)$idusuario));
}

function mcp_user_row_by_name($usuario) {
	$t = mcp_const('_DBT_USERS', 'usuarios');
	$u = mcp_const('_DBF_U_USER', 'usuario');
	$rows = mcp_all("SELECT * FROM `$t` WHERE `$u`=?", 's', array($usuario));
	return count($rows) === 1 ? $rows[0] : null;
}

/* Coincidencia por prefijo, como usercontrol.php (separadores * , espacio y saltos). */
function mcp_ip_in_list($list, $ip, $client_ip = '') {
	$list = str_replace(array('*', ',', "\n", "\r", "\t"), ' ', (string)$list);
	foreach (explode(' ', $list) as $p) {
		$p = trim($p);
		if ($p === '') continue;
		if ($ip !== '' && substr($ip, 0, strlen($p)) === $p) return true;
		if ($client_ip !== '' && substr($client_ip, 0, strlen($p)) === $p) return true;
	}
	return false;
}

/*
 * Comprueba que el usuario puede usar RAD ahora mismo.
 * $check_ip: true para aplicar IPpermitidas/IPdenegadas.
 * Devuelve '' si todo está bien o el motivo del rechazo.
 */
function mcp_user_check($row, $ip, $check_ip = true) {
	if (!$row) return 'Usuario inexistente';
	$act = mcp_const('_DBF_U_ACTIVE', 'activo');
	$checkActive = isset($GLOBALS['RAD_checkActiveUser']) ? $GLOBALS['RAD_checkActiveUser'] : '';
	if ($checkActive !== 'NO' && isset($row[$act]) && (string)$row[$act] === '0') return 'Usuario inactivo o bloqueado';

	$outdate = mcp_const('_DBF_U_OUTDATE', '');
	if ($outdate !== '' && !empty($row[$outdate])) {
		$s = $row[$outdate];
		if (strpos($s, '/') !== false) { $a = explode('/', $s); $s = $a[2].'-'.$a[1].'-'.$a[0]; }
		$t = strtotime($s);
		if ($t > 0 && time() > $t) return 'Usuario caducado';
	}
	$auto = mcp_const('_DBF_U_AUTOCHANGE', '');
	if ($auto !== '' && isset($row[$auto]) && $row[$auto] === 'S') return 'El usuario debe cambiar la clave en la web de RAD';

	// Cambio de clave periódico (mainfile.php obliga a cambiarla en la web).
	if (defined('_DEF_DAYSCHANGEPASS') && _DEF_DAYSCHANGEPASS !== '' && _DEF_DAYSCHANGEPASS > 0) {
		$f = isset($row['fechacambioclave']) ? (string)$row['fechacambioclave'] : '';
		$dif = 0;
		if ($f !== '--' && substr($f, 0, 2) !== '00' && $f !== '') $dif = floor((time() - strtotime($f)) / 86400);
		if ($f === '--' || substr($f, 0, 2) === '00' || $f === '' || $dif > _DEF_DAYSCHANGEPASS)
			return 'La clave ha caducado: cámbiala en la web de RAD';
	}

	if ($check_ip) {
		if (isset($row['IPdenegadas']) && trim($row['IPdenegadas']) !== '' && mcp_ip_in_list($row['IPdenegadas'], $ip))
			return 'IP denegada';
		if (isset($row['IPpermitidas']) && trim($row['IPpermitidas']) !== '' && !mcp_ip_in_list($row['IPpermitidas'], $ip))
			return 'IP no permitida';
	}
	return '';
}

/* Construye el array de sesión que deja login() en usercontrol.php. */
function mcp_build_session($row) {
	$T_MOD = mcp_const('_DBT_MODULES', 'modulos');
	$F_MID = mcp_const('_DBF_M_IDMODULE', 'idmodulo');
	$F_MPRF = mcp_const('_DBF_M_PROFILES', 'perfiles');
	$F_USER = mcp_const('_DBF_U_USER', 'usuario');
	$F_IDU = mcp_const('_DBF_U_IDUSER', 'idusuario');

	$admin = $row[mcp_const('_DBF_U_ADMIN', 'admin')];
	if ($admin === 'S') $admin = '1';
	$profiles = (string)$row[mcp_const('_DBF_U_PROFILES', 'perfil')];

	if (defined('_DBT_USERSGROUP') && defined('_DBF_UG_IDUSER') && defined('_DBF_UG_PROFILES')) {
		foreach (mcp_all('SELECT * FROM `'._DBT_USERSGROUP.'` WHERE `'._DBF_UG_IDUSER.'`=?', 's', array($row[$F_IDU])) as $g) {
			if ($g[_DBF_UG_PROFILES] != '') { if ($profiles != '') $profiles .= ','; $profiles .= $g[_DBF_UG_PROFILES]; }
		}
	}
	if ($profiles != '') $profiles = ','.$profiles.',';

	$tema = mcp_const('_DBF_U_THEME', 'tema');
	$theme = (isset($row[$tema]) && trim($row[$tema]) != '') ? $row[$tema] : (defined('_DEF_THEME') ? _DEF_THEME : '');

	$mods = '';
	foreach (explode(',', $profiles) as $p) {
		if ($p === '') continue;
		foreach (mcp_all("SELECT `$F_MID` AS id FROM `$T_MOD` WHERE `$F_MPRF` LIKE ?", 's', array('%,'.$p.',%')) as $m) {
			if ($m['id'] != '') { if ($mods != '') $mods .= ','; $mods .= $m['id']; }
		}
		if (defined('_DBT_MODSGROUP') && defined('_DBF_MG_PROFILES') && defined('_DBF_MG_IDMOD')) {
			foreach (mcp_all('SELECT * FROM `'._DBT_MODSGROUP.'` WHERE `'._DBF_MG_PROFILES.'`=?', 's', array($p)) as $m) {
				if ($m[_DBF_MG_IDMOD] != '') { if ($mods != '') $mods .= ','; $mods .= $m[_DBF_MG_IDMOD]; }
			}
		}
		if (defined('_DEF_THEME') && is_dir(MCP_DOCROOT.'/themes/'._DEF_THEME.$p)) $theme = _DEF_THEME.$p;
	}
	if (defined('_DBT_MODSUSER') && defined('_DBF_MU_IDUSER') && defined('_DBF_MU_IDMOD')) {
		foreach (mcp_all('SELECT * FROM `'._DBT_MODSUSER.'` WHERE `'._DBF_MU_IDUSER.'`=?', 's', array($row[$F_IDU])) as $m) {
			if ($m[_DBF_MU_IDMOD] != '') { if ($mods != '') $mods .= ','; $mods .= $m[_DBF_MU_IDMOD]; }
		}
	}
	if ($mods != '') $mods = ','.$mods.',';

	$s = array(
		'SESSION_admin' => (string)$admin,
		'SESSION_user' => base64_encode($row[$F_USER]),
		'SESSION_name' => base64_encode((string)$row[mcp_const('_DBF_U_NAME', 'nombre')]),
		'SESSION_profiles' => $profiles,
		'SESSION_idmods' => $mods,
		'SESSION_lang' => (string)$row[mcp_const('_DBF_U_LANGUAGE', 'lang')],
		'SESSION_theme' => (string)$theme,
		'SESSION_popserver' => (string)@$row[mcp_const('_DBF_U_POP_SERVER', 'popserver')],
		'SESSION_smtpserver' => (string)@$row[mcp_const('_DBF_U_SMTP_SERVER', 'smtpserver')],
		'SESSION_popuser' => (string)@$row[mcp_const('_DBF_U_POP_USER', 'popuser')],
		'SESSION_poppassword' => (string)@$row[mcp_const('_DBF_U_POP_PASSWORD', 'poppassword')],
		'SESSION_timeLoginInit' => time(),
		'SESSION_device' => 'N',
		'SESSION_mcp' => '1',
	);
	foreach ($row as $k => $v) {
		if ($k === 'clave' || $k === 'usuario' || $k === 'nombre') {
			if ($k === 'usuario') $s['SESSION_U_usuario'] = base64_encode($v);
			continue;
		}
		$s['SESSION_U_'.$k] = $v === null ? '' : (string)$v;
	}
	return $s;
}

function mcp_session_is_admin($s) {
	if (empty($s['SESSION_user'])) return false;
	return (isset($s['SESSION_admin']) && $s['SESSION_admin'] === '1') || (isset($s['SESSION_U_admin']) && $s['SESSION_U_admin'] === '1');
}

/* Perfiles autorizados a usar el MCP (allowed_profiles vacío = todos). */
function mcp_user_allowed_profiles($profiles_csv, $is_admin) {
	$allow = (array)mcp_cfg('allowed_profiles', array());
	if (!$allow || $is_admin) return true;
	foreach (explode(',', (string)$profiles_csv) as $p) if ($p !== '' && in_array($p, $allow, true)) return true;
	return false;
}
