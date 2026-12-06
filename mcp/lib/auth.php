<?php
/*
 * Autenticación de cada llamada MCP: token Bearer (personal u OAuth) guardado
 * con hash SHA-256, revocable y con caducidad. El token identifica al usuario
 * de RAD; la sesión se reconstruye en cada llamada a partir de la fila actual
 * de usuarios, así que un cambio de perfiles o un bloqueo se aplica al momento.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

define('MCP_PREFIX_PAT', 'radmcp_pat_');
define('MCP_PREFIX_AT', 'radmcp_at_');
define('MCP_PREFIX_RT', 'radmcp_rt_');

function mcp_bearer($headers) {
	$h = mcp_header($headers, 'Authorization');
	if ($h === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) $h = $_SERVER['HTTP_AUTHORIZATION'];
	if (!preg_match('/^Bearer\s+([A-Za-z0-9_\-\.]{20,200})\s*$/', $h, $m)) return '';
	return $m[1];
}

function mcp_scope_norm($scope) {
	$out = array();
	foreach (preg_split('/[\s,]+/', (string)$scope) as $s) if (in_array($s, array('rad.read', 'rad.write', 'rad.dev'), true)) $out[$s] = true;
	$out['rad.read'] = true;
	$order = array();
	foreach (array('rad.read', 'rad.write', 'rad.dev') as $s) if (isset($out[$s])) $order[] = $s;
	return implode(' ', $order);
}

/* Permisos que se pueden conceder ahora (rad.dev solo si el generador por MCP está activado). */
function mcp_scopes_supported() {
	return mcp_cfg('dev_enabled') ? array('rad.read', 'rad.write', 'rad.dev') : array('rad.read', 'rad.write');
}

/* El token permite usar el generador (y la configuración lo permite). RAD decide después si el usuario puede. */
function mcp_can_dev($ctx) {
	return mcp_cfg('dev_enabled') && strpos(' '.$ctx['scope'].' ', ' rad.dev ') !== false;
}

/* En una página web de RAD (sesión del usuario): ¿RAD le deja abrir el Generador? */
function mcp_dev_user_allowed() {
	if (!mcp_cfg('dev_enabled') || !is_user()) return false;
	$T = mcp_const('_DBT_MODULES', 'modulos');
	$r = mcp_one("SELECT idmodulo FROM `$T` WHERE directorio='phpGenRAD' AND fichero='indexRAD' AND activo='1' LIMIT 1");
	if (!$r) return false;
	if (is_admin()) return true;
	return function_exists('is_modulepermitted') && is_modulepermitted($r['idmodulo'], 'phpGenRAD', 'indexRAD');
}

/*
 * Devuelve array('ok'=>true, ...contexto) o array('ok'=>false, 'error'=>..., 'status'=>401|403).
 */
function mcp_auth_token($token, $ip) {
	if ($token === '' || (strpos($token, MCP_PREFIX_PAT) !== 0 && strpos($token, MCP_PREFIX_AT) !== 0))
		return array('ok' => false, 'status' => 401, 'error' => 'invalid_token');
	$t = mcp_one('SELECT * FROM mcp_tokens WHERE token_hash=?', 's', array(mcp_hash($token)));
	if (!$t || $t['revoked_at'] !== null) return array('ok' => false, 'status' => 401, 'error' => 'invalid_token');
	if (strtotime($t['expires_at']) < time()) return array('ok' => false, 'status' => 401, 'error' => 'invalid_token', 'expired' => true);
	$expect = $t['kind'] === 'pat' ? MCP_PREFIX_PAT : MCP_PREFIX_AT;
	if (strpos($token, $expect) !== 0) return array('ok' => false, 'status' => 401, 'error' => 'invalid_token');

	$row = mcp_user_row_by_id($t['idusuario']);
	$F_USER = mcp_const('_DBF_U_USER', 'usuario');
	if (!$row || (string)$row[$F_USER] !== (string)$t['usuario'])
		return array('ok' => false, 'status' => 401, 'error' => 'invalid_token', 'reason' => 'Usuario inexistente o renombrado');
	$chk = in_array(mcp_cfg('check_ip'), array('call', 'both'), true);
	$why = mcp_user_check($row, $ip, $chk);
	if ($why !== '') return array('ok' => false, 'status' => 403, 'error' => 'access_denied', 'reason' => $why, 'usuario' => $t['usuario'], 'token_id' => (int)$t['id']);

	$session = mcp_build_session($row);
	if (!mcp_user_allowed_profiles($session['SESSION_profiles'], mcp_session_is_admin($session)))
		return array('ok' => false, 'status' => 403, 'error' => 'access_denied', 'reason' => 'El perfil del usuario no tiene acceso al conector MCP', 'usuario' => $t['usuario'], 'token_id' => (int)$t['id']);

	if ($t['last_used_at'] === null || strtotime($t['last_used_at']) < time() - 60 || $t['last_ip'] !== $ip)
		mcp_exec('UPDATE mcp_tokens SET last_used_at=?, last_ip=? WHERE id=?', 'ssi', array(mcp_now(), $ip, (int)$t['id']));

	return array('ok' => true, 'token_id' => (int)$t['id'], 'kind' => $t['kind'], 'scope' => mcp_scope_norm($t['scope']),
		'usuario' => (string)$row[$F_USER], 'idusuario' => (int)$t['idusuario'],
		'nombre' => (string)$row[mcp_const('_DBF_U_NAME', 'nombre')], 'session' => $session,
		'admin' => mcp_session_is_admin($session), 'ip' => $ip, 'expires_at' => $t['expires_at'], 'client_id' => $t['client_id']);
}

function mcp_can_write($ctx) {
	return strpos(' '.$ctx['scope'].' ', ' rad.write ') !== false;
}

/* Crea un token personal. Devuelve el token en claro (solo se muestra una vez). */
function mcp_token_create_pat($idusuario, $usuario, $name, $days, $scope, $ip) {
	$tok = MCP_PREFIX_PAT.mcp_random(32);
	$days = max(1, min((int)mcp_cfg('token_max_days', 365), (int)$days));
	$r = mcp_exec('INSERT INTO mcp_tokens (kind, idusuario, usuario, name, scope, token_hash, token_hint, expires_at, created_at, created_ip)
		VALUES (\'pat\', ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'issssssss', array((int)$idusuario, $usuario, mb_substr($name, 0, 120, 'UTF-8'),
		mcp_scope_norm($scope), mcp_hash($tok), substr($tok, 0, 15).'…', mcp_dt(time() + $days * 86400), mcp_now(), $ip));
	return $r ? $tok : null;
}

function mcp_token_revoke($id, $by, $idusuario = null) {
	if ($idusuario === null)
		return mcp_exec('UPDATE mcp_tokens SET revoked_at=?, revoked_by=? WHERE id=? AND revoked_at IS NULL', 'ssi', array(mcp_now(), $by, (int)$id));
	return mcp_exec('UPDATE mcp_tokens SET revoked_at=?, revoked_by=? WHERE id=? AND idusuario=? AND revoked_at IS NULL',
		'ssii', array(mcp_now(), $by, (int)$id, (int)$idusuario));
}
