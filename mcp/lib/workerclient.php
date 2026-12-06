<?php
/*
 * Llamada de mcp.php a worker.php: una petición HTTP local por acción,
 * firmada con HMAC-SHA256 (secreto en mcp_settings), con caducidad de 60 s
 * y nonce de un solo uso. Cada acción se ejecuta así en un proceso PHP
 * limpio, porque RAD guarda todo en variables globales y solo admite un
 * usuario y un módulo por petición.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

define('MCP_WORKER_MARK', "\n@@MCP-RESULT@@");

function mcp_worker_url() {
	$u = (string)mcp_cfg('worker_url');
	$path = parse_url(mcp_public_base(), PHP_URL_PATH);
	if (!$path) $path = '/';
	if ($u === '') {
		// Por defecto, este mismo servidor por 127.0.0.1, con el esquema y el puerto por los que llegó la petición.
		$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
		$port = isset($_SERVER['SERVER_PORT']) ? (int)$_SERVER['SERVER_PORT'] : 0;
		$u = ($https ? 'https' : 'http').'://127.0.0.1'.($port && $port !== ($https ? 443 : 80) ? ':'.$port : '');
	}
	return rtrim($u, '/').$path.'modules/'.MCP_MODDIR.'/worker.php';
}

/*
 * $job = array('action'=>..., 'idmod'=>..., 'args'=>array(...))
 * $ctx = array('session'=>array, 'ip'=>string, 'usuario'=>string, 'scope'=>string)
 * Devuelve array('ok'=>bool, 'result'=>..., 'error'=>..., 'messages'=>array)
 */
function mcp_worker_call($job, $ctx) {
	$secret = mcp_worker_secret();
	if (!$secret) return array('ok' => false, 'error' => 'El módulo MCP no está instalado (falta el secreto del ejecutor).');
	$payload = array(
		'v' => 1,
		'ts' => time(),
		'nonce' => bin2hex(random_bytes(16)),
		'session' => $ctx['session'],
		'ip' => $ctx['ip'],
		'usuario' => $ctx['usuario'],
		'job' => $job,
	);
	$p = base64_encode(mcp_json($payload));
	$body = mcp_json(array('p' => $p, 's' => hash_hmac('sha256', $p, $secret)));
	$url = mcp_worker_url();
	$host = parse_url(mcp_public_base(), PHP_URL_HOST);
	$headers = array('Content-Type: application/json', 'Host: '.$host, 'X-MCP-Forwarded-Proto: '.parse_url(mcp_public_base(), PHP_URL_SCHEME));
	$timeout = (int)mcp_cfg('worker_timeout', 60);

	$raw = false; $code = 0;
	if (function_exists('curl_init')) {
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
			CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
		));
		$raw = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
	} else {
		$ctxs = stream_context_create(array('http' => array('method' => 'POST', 'header' => implode("\r\n", $headers),
			'content' => $body, 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0)));
		$raw = @file_get_contents($url, false, $ctxs);
		if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
	}
	if ($raw === false || $raw === '') {
		error_log('RAD MCP: el ejecutor no responde en '.$url.' (HTTP '.$code.')');
		return array('ok' => false, 'error' => 'El ejecutor interno no responde.');
	}
	$pos = strrpos($raw, MCP_WORKER_MARK);
	if ($pos === false) {
		error_log('RAD MCP: respuesta del ejecutor sin marca (HTTP '.$code.'): '.substr($raw, 0, 300));
		return array('ok' => false, 'error' => 'Respuesta no válida del ejecutor interno.');
	}
	$res = json_decode(substr($raw, $pos + strlen(MCP_WORKER_MARK)), true);
	if (!is_array($res)) return array('ok' => false, 'error' => 'Respuesta no válida del ejecutor interno.');
	return $res;
}
