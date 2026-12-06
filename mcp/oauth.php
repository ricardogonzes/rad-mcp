<?php
/*
 * RAD MCP - servidor de autorización OAuth 2.1 (para claude.ai y Claude Code).
 *
 *   Emisor (issuer):  https://<tu-rad>/modules/mcp/oauth.php
 *   /.well-known/oauth-protected-resource   metadatos del recurso (RFC 9728)
 *   /.well-known/oauth-authorization-server metadatos del servidor (RFC 8414)
 *   /.well-known/openid-configuration       idem (descubrimiento por ruta del emisor)
 *   /register   registro dinámico de clientes (RFC 7591)
 *   /authorize  redirige a la página de consentimiento dentro de RAD (login web de RAD)
 *   /token      authorization_code (PKCE S256 obligatorio) y refresh_token (rotatorio)
 *   /revoke     revocación (RFC 7009)
 */
define('MCP_RAD', 1);
require __DIR__.'/lib/common.php';
require __DIR__.'/lib/store.php';
require __DIR__.'/lib/session.php';
require __DIR__.'/lib/auth.php';

$__mcp_path = isset($_SERVER['PATH_INFO']) ? $_SERVER['PATH_INFO'] : '';
if ($__mcp_path === '' && isset($_SERVER['REQUEST_URI'])) {
	$__u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
	$__p = strpos($__u, '/oauth.php');
	if ($__p !== false) $__mcp_path = substr($__u, $__p + strlen('/oauth.php'));
}
$__mcp_method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$__mcp_headers = mcp_request_headers();
$__mcp_server = $_SERVER;
$__mcp_get = $_GET;
$__mcp_post = $_POST;
$__mcp_body = $__mcp_method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, 65536) : '';
$__mcp_cors = array('Access-Control-Allow-Origin: *', 'Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Protocol-Version',
	'Access-Control-Allow-Methods: GET, POST, OPTIONS');

if ($__mcp_method === 'OPTIONS') { foreach ($__mcp_cors as $h) header($h); http_response_code(204); exit; }
if (!mcp_cfg('enabled') || !mcp_cfg('oauth_enabled')) mcp_fail_plain(503, 'OAuth de RAD MCP desactivado.');

mcp_boot_prepare();
include MCP_DOCROOT.'/mainfile.php';
mcp_boot_done();
mcp_oauth_main($__mcp_path, $__mcp_method, $__mcp_headers, $__mcp_server, $__mcp_get, $__mcp_post, $__mcp_body, $__mcp_cors);

function mcp_oauth_err($code, $err, $desc, $cors, $extra = array()) {
	mcp_send_json($code, array('error' => $err, 'error_description' => $desc), array_merge($cors, $extra));
}

function mcp_oauth_main($path, $method, $headers, $server, $get, $post, $body, $cors) {
	if (!mcp_tables_installed()) mcp_fail_plain(503, 'RAD MCP no está instalado.');
	$ip = mcp_client_ip($server, $headers);
	$path = '/'.trim($path, '/');
	$issuer = mcp_issuer();
	$scopes = mcp_scopes_supported();

	if ($path === '/.well-known/oauth-protected-resource' || strpos($path, '/.well-known/oauth-protected-resource/') === 0) {
		mcp_send_json(200, array('resource' => mcp_endpoint_url(), 'authorization_servers' => array($issuer),
			'scopes_supported' => $scopes, 'bearer_methods_supported' => array('header'),
			'resource_name' => 'RAD'.(defined('_DEF_SITENAME') ? ' - '._DEF_SITENAME : '')), $cors);
	}
	if ($path === '/.well-known/oauth-authorization-server' || $path === '/.well-known/openid-configuration') {
		$meta = array('issuer' => $issuer,
			'authorization_endpoint' => $issuer.'/authorize', 'token_endpoint' => $issuer.'/token',
			'revocation_endpoint' => $issuer.'/revoke',
			'response_types_supported' => array('code'), 'grant_types_supported' => array('authorization_code', 'refresh_token'),
			'code_challenge_methods_supported' => array('S256'),
			'token_endpoint_auth_methods_supported' => array('none', 'client_secret_post', 'client_secret_basic'),
			'revocation_endpoint_auth_methods_supported' => array('none', 'client_secret_post', 'client_secret_basic'),
			'scopes_supported' => $scopes, 'response_modes_supported' => array('query'),
			'authorization_response_iss_parameter_supported' => true,
			'service_documentation' => mcp_rad_url('V_dir='.MCP_MODDIR.'&V_mod=mistokens'));
		if (mcp_cfg('oauth_dcr_enabled')) $meta['registration_endpoint'] = $issuer.'/register';
		mcp_send_json(200, $meta, $cors);
	}

	$rate = mcp_cfg('rate');
	if (in_array($path, array('/register', '/authorize', '/token'), true) && mcp_rate_hit('oa:'.$ip, (int)$rate['oauth_per_hour'], 3600))
		mcp_oauth_err(429, 'slow_down', 'Demasiadas peticiones', $cors, array('Retry-After: 600'));

	if ($path === '/register') {
		if ($method !== 'POST') mcp_oauth_err(405, 'invalid_request', 'Usa POST', $cors);
		if (!mcp_cfg('oauth_dcr_enabled')) mcp_oauth_err(403, 'access_denied', 'Registro dinámico desactivado', $cors);
		mcp_oauth_register(json_decode($body, true), $ip, $cors);
	}
	if ($path === '/authorize') mcp_oauth_authorize($method === 'POST' ? $post : $get, $cors);
	if ($path === '/token') {
		if ($method !== 'POST') mcp_oauth_err(405, 'invalid_request', 'Usa POST', $cors);
		mcp_oauth_token($post, $headers, $ip, $cors);
	}
	if ($path === '/revoke') {
		if ($method !== 'POST') mcp_oauth_err(405, 'invalid_request', 'Usa POST', $cors);
		$t = isset($post['token']) ? (string)$post['token'] : '';
		if ($t !== '') {
			$h = mcp_hash($t);
			mcp_exec("UPDATE mcp_tokens SET revoked_at=?, revoked_by='oauth-revoke' WHERE kind='oauth' AND revoked_at IS NULL AND (token_hash=? OR refresh_hash=?)",
				'sss', array(mcp_now(), $h, $h));
		}
		mcp_send_json(200, new stdClass(), $cors);
	}
	mcp_oauth_err(404, 'invalid_request', 'Ruta desconocida', $cors);
}

function mcp_redirect_ok($uri) {
	$p = parse_url($uri);
	if (!$p || empty($p['scheme']) || empty($p['host']) || isset($p['fragment'])) return false;
	$host = strtolower($p['host']);
	$local = in_array($host, array('localhost', '127.0.0.1', '[::1]', '::1'), true);
	if ($p['scheme'] !== 'https' && !($p['scheme'] === 'http' && $local)) return false;
	$allow = (array)mcp_cfg('oauth_redirect_hosts');
	if ($allow && !$local) {
		foreach ($allow as $a) if (strtolower($a) === $host || fnmatch(strtolower($a), $host)) return true;
		return false;
	}
	return true;
}

function mcp_oauth_register($req, $ip, $cors) {
	if (!is_array($req)) mcp_oauth_err(400, 'invalid_client_metadata', 'JSON no válido', $cors);
	$uris = isset($req['redirect_uris']) && is_array($req['redirect_uris']) ? array_values($req['redirect_uris']) : array();
	if (!$uris || count($uris) > 10) mcp_oauth_err(400, 'invalid_redirect_uri', 'Faltan redirect_uris', $cors);
	foreach ($uris as $u) if (!is_string($u) || strlen($u) > 500 || !mcp_redirect_ok($u)) mcp_oauth_err(400, 'invalid_redirect_uri', 'redirect_uri no admitida', $cors);
	$method = isset($req['token_endpoint_auth_method']) ? (string)$req['token_endpoint_auth_method'] : 'none';
	if (!in_array($method, array('none', 'client_secret_post', 'client_secret_basic'), true)) $method = 'none';
	$gt = isset($req['grant_types']) && is_array($req['grant_types']) ? $req['grant_types'] : array('authorization_code', 'refresh_token');
	foreach ($gt as $g) if (!in_array($g, array('authorization_code', 'refresh_token'), true)) mcp_oauth_err(400, 'invalid_client_metadata', 'grant_type no admitido', $cors);
	$name = isset($req['client_name']) && is_string($req['client_name']) ? mb_substr(trim(strip_tags($req['client_name'])), 0, 100, 'UTF-8') : '';
	if ($name === '') $name = parse_url($uris[0], PHP_URL_HOST);
	$cid = 'radmcp_'.mcp_random(18);
	$secret = $method === 'none' ? null : mcp_random(32);
	mcp_exec('INSERT INTO mcp_clients (client_id, secret_hash, name, redirect_uris, auth_method, created_at, created_ip) VALUES (?, ?, ?, ?, ?, ?, ?)',
		'sssssss', array($cid, $secret ? mcp_hash($secret) : null, $name, json_encode($uris), $method, mcp_now(), $ip));
	$out = array('client_id' => $cid, 'client_id_issued_at' => time(), 'client_name' => $name, 'redirect_uris' => $uris,
		'token_endpoint_auth_method' => $method, 'grant_types' => array('authorization_code', 'refresh_token'),
		'response_types' => array('code'), 'scope' => implode(' ', mcp_scopes_supported()));
	if ($secret) { $out['client_secret'] = $secret; $out['client_secret_expires_at'] = 0; }
	mcp_send_json(201, $out, $cors);
}

function mcp_client($cid) {
	if (!is_string($cid) || !preg_match('/^radmcp_[A-Za-z0-9_-]{10,40}$/', $cid)) return null;
	return mcp_one('SELECT * FROM mcp_clients WHERE client_id=?', 's', array($cid));
}

/* /authorize: valida la petición, la guarda 10 minutos y manda al usuario a la
 * página de consentimiento de RAD (index.php?V_dir=mcp&V_mod=authorize), que
 * pide el login web de RAD si no hay sesión. */
function mcp_oauth_authorize($q, $cors) {
	$g = function ($k) use ($q) { return isset($q[$k]) && is_string($q[$k]) ? $q[$k] : ''; };
	$client = mcp_client($g('client_id'));
	$ru = $g('redirect_uri');
	if (!$client) mcp_fail_plain(400, 'OAuth: client_id desconocido.');
	$uris = json_decode($client['redirect_uris'], true);
	if ($ru === '' && is_array($uris) && count($uris) === 1) $ru = $uris[0];
	if (!is_array($uris) || !in_array($ru, $uris, true)) mcp_fail_plain(400, 'OAuth: redirect_uri no registrada para este cliente.');
	$back = function ($err, $desc) use ($ru, $g) {
		$u = $ru.(strpos($ru, '?') === false ? '?' : '&').http_build_query(array('error' => $err, 'error_description' => $desc,
			'state' => $g('state'), 'iss' => mcp_issuer()));
		while (ob_get_level() > 0) ob_end_clean();
		header_remove(); header('Location: '.$u, true, 302); exit;
	};
	if ($g('response_type') !== 'code') $back('unsupported_response_type', 'Solo response_type=code');
	if ($g('code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $g('code_challenge')))
		$back('invalid_request', 'PKCE S256 obligatorio');
	$res = $g('resource');
	if ($res !== '' && rtrim($res, '/') !== rtrim(mcp_endpoint_url(), '/')) $back('invalid_target', 'resource desconocido');
	if (strlen($g('state')) > 500) $back('invalid_request', 'state demasiado largo');
	$scope = mcp_scope_norm($g('scope') !== '' ? $g('scope') : 'rad.read rad.write');
	if (!mcp_cfg('dev_enabled')) $scope = trim(str_replace('rad.dev', '', $scope));
	$id = mcp_random(32);
	mcp_exec('INSERT INTO mcp_oauth_req (id, client_id, params, csrf, expires_at) VALUES (?, ?, ?, ?, ?)', 'sssss', array(
		$id, $client['client_id'], json_encode(array('redirect_uri' => $ru, 'state' => $g('state'), 'code_challenge' => $g('code_challenge'),
		'scope' => $scope, 'resource' => $res)), mcp_random(32), mcp_dt(time() + 600)));
	while (ob_get_level() > 0) ob_end_clean();
	header_remove();
	header('Location: '.mcp_rad_url('V_dir='.MCP_MODDIR.'&V_mod=authorize&mcp_req='.$id), true, 302);
	exit;
}

function mcp_oauth_client_auth($client, $post, $headers, $cors) {
	$sec = isset($post['client_secret']) ? (string)$post['client_secret'] : '';
	$h = mcp_header($headers, 'Authorization');
	if (preg_match('/^Basic\s+(.+)$/i', $h, $m)) {
		$d = explode(':', (string)base64_decode($m[1]), 2);
		if (count($d) === 2 && urldecode($d[0]) === $client['client_id']) $sec = urldecode($d[1]);
	}
	if ($client['auth_method'] === 'none') return;
	if ($sec === '' || !hash_equals((string)$client['secret_hash'], mcp_hash($sec))) mcp_oauth_err(401, 'invalid_client', 'Autenticación de cliente no válida', $cors);
}

function mcp_oauth_issue($client_id, $user, $scope, $cors, $token_row_id = null) {
	$at = MCP_PREFIX_AT.mcp_random(32);
	$rt = MCP_PREFIX_RT.mcp_random(32);
	$ttl = max(300, (int)mcp_cfg('access_token_ttl', 3600));
	$rexp = mcp_dt(time() + max(1, (int)mcp_cfg('refresh_token_days', 30)) * 86400);
	if ($token_row_id === null) {
		$client = mcp_client($client_id);
		mcp_exec('INSERT INTO mcp_tokens (kind, idusuario, usuario, name, client_id, scope, token_hash, token_hint, expires_at, refresh_hash, refresh_expires_at, created_at, created_ip)
			VALUES (\'oauth\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'isssssssssss', array((int)$user['idusuario'], $user['usuario'],
			$client ? $client['name'] : 'OAuth', $client_id, $scope, mcp_hash($at), substr($at, 0, 14).'…', mcp_dt(time() + $ttl),
			mcp_hash($rt), $rexp, mcp_now(), $user['ip']));
	} else {
		mcp_exec('UPDATE mcp_tokens SET token_hash=?, token_hint=?, expires_at=?, refresh_prev_hash=refresh_hash, refresh_hash=?, refresh_expires_at=? WHERE id=?',
			'sssssi', array(mcp_hash($at), substr($at, 0, 14).'…', mcp_dt(time() + $ttl), mcp_hash($rt), $rexp, (int)$token_row_id));
	}
	mcp_exec('UPDATE mcp_clients SET last_used_at=? WHERE client_id=?', 'ss', array(mcp_now(), $client_id));
	mcp_send_json(200, array('access_token' => $at, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'refresh_token' => $rt, 'scope' => $scope), $cors);
}

function mcp_oauth_token($post, $headers, $ip, $cors) {
	$gt = isset($post['grant_type']) ? (string)$post['grant_type'] : '';
	$cid = isset($post['client_id']) ? (string)$post['client_id'] : '';
	if ($cid === '' && preg_match('/^Basic\s+(.+)$/i', mcp_header($headers, 'Authorization'), $m)) {
		$d = explode(':', (string)base64_decode($m[1]), 2);
		$cid = urldecode($d[0]);
	}
	$client = mcp_client($cid);
	if (!$client) mcp_oauth_err(401, 'invalid_client', 'Cliente desconocido', $cors);
	mcp_oauth_client_auth($client, $post, $headers, $cors);
	$chk_issue = in_array(mcp_cfg('check_ip'), array('issue', 'both'), true);

	if ($gt === 'authorization_code') {
		$code = isset($post['code']) ? (string)$post['code'] : '';
		$c = $code !== '' ? mcp_one('SELECT * FROM mcp_codes WHERE code_hash=?', 's', array(mcp_hash($code))) : null;
		if ($c) mcp_exec('DELETE FROM mcp_codes WHERE code_hash=?', 's', array($c['code_hash'])); // un solo uso
		if (!$c || strtotime($c['expires_at']) < time() || $c['client_id'] !== $client['client_id'])
			mcp_oauth_err(400, 'invalid_grant', 'Código no válido o caducado', $cors);
		$ru = isset($post['redirect_uri']) ? (string)$post['redirect_uri'] : '';
		if ($ru !== '' && $ru !== $c['redirect_uri']) mcp_oauth_err(400, 'invalid_grant', 'redirect_uri distinta', $cors);
		$ver = isset($post['code_verifier']) ? (string)$post['code_verifier'] : '';
		if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $ver) || !hash_equals($c['code_challenge'], mcp_b64url(hash('sha256', $ver, true))))
			mcp_oauth_err(400, 'invalid_grant', 'PKCE no válido', $cors);
		$res = isset($post['resource']) ? (string)$post['resource'] : '';
		if ($res !== '' && rtrim($res, '/') !== rtrim(mcp_endpoint_url(), '/')) mcp_oauth_err(400, 'invalid_target', 'resource desconocido', $cors);
		$row = mcp_user_row_by_id($c['idusuario']);
		if (!$row || $row[mcp_const('_DBF_U_USER', 'usuario')] !== $c['usuario']) mcp_oauth_err(400, 'invalid_grant', 'Usuario no válido', $cors);
		$why = mcp_user_check($row, $ip, $chk_issue);
		if ($why !== '') mcp_oauth_err(400, 'invalid_grant', $why, $cors);
		mcp_oauth_issue($client['client_id'], array('idusuario' => (int)$c['idusuario'], 'usuario' => $c['usuario'], 'ip' => $ip), $c['scope'], $cors);
	}
	if ($gt === 'refresh_token') {
		$rt = isset($post['refresh_token']) ? (string)$post['refresh_token'] : '';
		if (strpos($rt, MCP_PREFIX_RT) !== 0) mcp_oauth_err(400, 'invalid_grant', 'refresh_token no válido', $cors);
		$h = mcp_hash($rt);
		$t = mcp_one("SELECT * FROM mcp_tokens WHERE kind='oauth' AND refresh_hash=?", 's', array($h));
		if (!$t) {
			// Reutilización de un refresh ya rotado: posible robo, se revoca toda la concesión.
			$old = mcp_one("SELECT id FROM mcp_tokens WHERE kind='oauth' AND refresh_prev_hash=?", 's', array($h));
			if ($old) mcp_token_revoke($old['id'], 'refresh-reutilizado');
			mcp_oauth_err(400, 'invalid_grant', 'refresh_token no válido', $cors);
		}
		if ($t['revoked_at'] !== null || strtotime($t['refresh_expires_at']) < time() || $t['client_id'] !== $client['client_id'])
			mcp_oauth_err(400, 'invalid_grant', 'refresh_token caducado o revocado', $cors);
		$row = mcp_user_row_by_id($t['idusuario']);
		if (!$row || $row[mcp_const('_DBF_U_USER', 'usuario')] !== $t['usuario']) mcp_oauth_err(400, 'invalid_grant', 'Usuario no válido', $cors);
		$why = mcp_user_check($row, $ip, $chk_issue);
		if ($why !== '') mcp_oauth_err(400, 'invalid_grant', $why, $cors);
		$scope = mcp_scope_norm($t['scope']);
		if (isset($post['scope']) && $post['scope'] !== '') {
			$want = explode(' ', mcp_scope_norm($post['scope']));
			foreach ($want as $s) if (strpos(' '.$scope.' ', ' '.$s.' ') === false) mcp_oauth_err(400, 'invalid_scope', 'scope mayor que el concedido', $cors);
		}
		mcp_oauth_issue($client['client_id'], array('idusuario' => (int)$t['idusuario'], 'usuario' => $t['usuario'], 'ip' => $ip), $scope, $cors, (int)$t['id']);
	}
	mcp_oauth_err(400, 'unsupported_grant_type', 'grant_type no admitido', $cors);
}
