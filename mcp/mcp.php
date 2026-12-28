<?php
/*
 * RAD MCP - endpoint MCP remoto (Streamable HTTP).
 *
 *   URL: https://<tu-rad>/modules/mcp/mcp.php
 *   Autenticación: Authorization: Bearer <token personal u OAuth>
 *
 * Arranca RAD sin sesión de navegador (solo para tener la configuración y la
 * conexión a la base de datos), autentica el token, construye la sesión RAD del
 * usuario y delega cada herramienta en worker.php.
 */
define('MCP_RAD', 1);
require __DIR__.'/lib/common.php';
require __DIR__.'/lib/store.php';
require __DIR__.'/lib/session.php';
require __DIR__.'/lib/auth.php';
require __DIR__.'/lib/workerclient.php';
require __DIR__.'/lib/tools.php';
require __DIR__.'/lib/protocol.php';

$__mcp_method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$__mcp_headers = mcp_request_headers();
$__mcp_server = $_SERVER;
// put_file con base64 necesita peticiones mayores que 1 MB: el tope sale de files.upload_max_bytes.
$__mcp_fc = (array)mcp_cfg('files');
$__mcp_max = 1048576;
if (!empty($__mcp_fc['enabled']) && !empty($__mcp_fc['upload'])) $__mcp_max = max($__mcp_max, (int)ceil((int)$__mcp_fc['upload_max_bytes'] * 4 / 3) + 262144);
$__mcp_body = $__mcp_method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, $__mcp_max) : '';

$__mcp_cors = array('Access-Control-Allow-Origin: *',
	'Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version, Last-Event-ID',
	'Access-Control-Expose-Headers: WWW-Authenticate, Mcp-Session-Id', 'Access-Control-Allow-Methods: POST, GET, OPTIONS');
if ($__mcp_method === 'OPTIONS') {
	foreach ($__mcp_cors as $h) header($h);
	http_response_code(204);
	exit;
}
if ($__mcp_method !== 'POST') {
	foreach ($__mcp_cors as $h) header($h);
	header('Allow: POST, OPTIONS');
	http_response_code(405);
	header('Content-Type: text/plain; charset=utf-8');
	echo "RAD MCP: usa POST con JSON-RPC (Streamable HTTP, sin SSE).";
	exit;
}
if (!mcp_cfg('enabled')) mcp_fail_plain(503, 'RAD MCP desactivado.');

mcp_boot_prepare();
include MCP_DOCROOT.'/mainfile.php';
mcp_boot_done();
mcp_front_main($__mcp_headers, $__mcp_server, $__mcp_body, $__mcp_cors);

function mcp_front_main($headers, $server, $body, $cors) {
	if (!mcp_tables_installed()) mcp_fail_plain(503, 'RAD MCP no está instalado: entra como administrador en index.php?V_dir='.MCP_MODDIR.'&V_mod=install');
	$t0 = microtime(true);
	$ip = mcp_client_ip($server, $headers);
	$rate = mcp_cfg('rate');
	$resmeta = mcp_issuer().'/.well-known/oauth-protected-resource';
	$www = 'WWW-Authenticate: Bearer realm="RAD MCP", resource_metadata="'.$resmeta.'"';

	// Demasiados tokens erróneos desde esta IP: se rechazan los erróneos sin más
	// trabajo, pero un token válido sigue entrando (varios clientes pueden compartir
	// IP y si no bastaría con mandar 20 tokens falsos para dejar fuera a todos;
	// adivinar uno es inviable).
	$af_blocked = mcp_rate_count('af:'.$ip, 3600) >= (int)$rate['auth_failures_per_hour'];

	$auth = mcp_auth_token(mcp_bearer($headers), $ip);
	if (!$auth['ok'] && $af_blocked && $auth['status'] === 401)
		mcp_send_json(429, mcp_rpc_error(null, -32000, 'Demasiados intentos fallidos. Prueba más tarde.'), array_merge($cors, array('Retry-After: 900')));
	if (!$auth['ok']) {
		$tok = mcp_bearer($headers);
		if ($tok !== '' && $auth['status'] === 401) mcp_rate_hit('af:'.$ip, 1000000, 3600);
		mcp_audit(array('usuario' => isset($auth['usuario']) ? $auth['usuario'] : '', 'token_id' => isset($auth['token_id']) ? $auth['token_id'] : null,
			'ip' => $ip, 'method' => 'auth', 'outcome' => 'denied',
			'message' => $tok === '' ? 'sin token' : (isset($auth['reason']) ? $auth['reason'] : (!empty($auth['expired']) ? 'token caducado' : 'token no válido')),
			'ms' => (int)((microtime(true) - $t0) * 1000)));
		if ($auth['status'] === 401) {
			$e = $tok === '' ? '' : ', error="invalid_token"';
			mcp_send_json(401, mcp_rpc_error(null, -32001, 'Autenticación requerida'), array_merge($cors, array($www.$e)));
		}
		mcp_send_json(403, mcp_rpc_error(null, -32003, 'Acceso denegado: '.(isset($auth['reason']) ? $auth['reason'] : '')), $cors);
	}

	$msg = json_decode($body, true);
	if ($body === '' || $msg === null) mcp_send_json(400, mcp_rpc_error(null, -32700, 'Parse error'), $cors);

	// Límite por usuario (cada mensaje cuenta).
	$n = is_array($msg) && array_values($msg) === $msg ? count($msg) : 1;
	for ($i = 0; $i < $n; $i++) {
		if (mcp_rate_hit('m:'.$auth['usuario'], (int)$rate['calls_per_minute'], 60) || mcp_rate_hit('h:'.$auth['usuario'], (int)$rate['calls_per_hour'], 3600)) {
			mcp_audit(array('usuario' => $auth['usuario'], 'token_id' => $auth['token_id'], 'ip' => $ip, 'method' => 'rate', 'outcome' => 'limited'));
			$rid = is_array($msg) && $n === 1 && isset($msg['id']) && (is_int($msg['id']) || is_string($msg['id'])) ? $msg['id'] : null;
			mcp_send_json(429, mcp_rpc_error($rid, -32000, 'Límite de llamadas superado. Espera un minuto.'), array_merge($cors, array('Retry-After: 60')));
		}
	}

	$batch = is_array($msg) && $msg && array_values($msg) === $msg;
	$list = $batch ? $msg : array($msg);
	if ($batch && count($list) > 20) mcp_send_json(400, mcp_rpc_error(null, -32600, 'Lote demasiado grande'), $cors);
	$out = array();
	foreach ($list as $m) {
		$t1 = microtime(true);
		$audit = array('usuario' => $auth['usuario'], 'token_id' => $auth['token_id'], 'ip' => $ip, 'method' => '', 'tool' => '', 'outcome' => '');
		$r = mcp_handle_message($m, $auth, $audit);
		// Se audita toda llamada (no las notificaciones, que no tienen respuesta).
		if ($audit['method'] !== '') {
			$audit['ms'] = (int)((microtime(true) - $t1) * 1000);
			if ($audit['outcome'] === '') {
				$audit['outcome'] = isset($r['error']) ? 'error' : 'ok';
				if (isset($r['error']['message'])) $audit['message'] = (string)$r['error']['message'];
			}
			mcp_audit($audit);
		}
		if ($r !== null) $out[] = $r;
	}
	if (!$out) {
		while (ob_get_level() > 0) ob_end_clean();
		header_remove();
		foreach ($cors as $h) header($h);
		http_response_code(202);
		exit;
	}
	mcp_send_json(200, $batch ? $out : $out[0], $cors);
}
