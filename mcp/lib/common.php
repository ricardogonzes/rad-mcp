<?php
/*
 * Utilidades comunes del módulo MCP: configuración, arranque de RAD sin
 * sesión real, JSON, UTF-8, aleatorios y validaciones.
 * Compatible con PHP 7.4 (RAD no funciona en PHP 8).
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

define('MCP_VERSION', '1.1.0');
define('MCP_DIR', dirname(__DIR__));                 // .../modules/mcp
define('MCP_DOCROOT', dirname(dirname(MCP_DIR)));    // docroot de RAD
define('MCP_MODDIR', basename(MCP_DIR));             // "mcp"

function mcp_cfg($key = null, $default = null) {
	static $cfg = null;
	if ($cfg === null) {
		$cfg = include MCP_DIR.'/config.mcp.php';
		if (is_file(MCP_DIR.'/config.mcp.local.php')) {
			$loc = include MCP_DIR.'/config.mcp.local.php';
			if (is_array($loc)) {
				foreach ($loc as $k => $v) {
					if ($k === 'rate' && is_array($v)) $cfg['rate'] = array_merge($cfg['rate'], $v);
					else $cfg[$k] = $v;
				}
			}
		}
	}
	if ($key === null) return $cfg;
	return array_key_exists($key, $cfg) ? $cfg[$key] : $default;
}

/* ------------------------------------------------------------------ texto */

function mcp_utf8($s) {
	if (!is_string($s)) return $s;
	if ($s === '' || preg_match('//u', $s)) return $s;
	return utf8_encode($s); // datos latin1 que no vienen convertidos
}

function mcp_utf8_deep($v) {
	if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = mcp_utf8_deep($x); return $v; }
	return mcp_utf8($v);
}

function mcp_json($v, $pretty = false) {
	$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
	if ($pretty) $flags |= JSON_PRETTY_PRINT;
	$s = json_encode(mcp_utf8_deep($v), $flags);
	return $s === false ? '{}' : $s;
}

function mcp_html2text($html, $max = 0) {
	$html = preg_replace('#<(script|style|noscript|template)\b.*?</\1>#is', ' ', $html);
	$html = preg_replace('#<br\s*/?>|</(p|div|tr|li|h[1-6]|table|ul|ol|fieldset|article|section)>#i', "\n", $html);
	$html = preg_replace('#</t[dh]>#i', "\t", $html);
	$txt = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
	$txt = preg_replace("/[ \t\x0B\f\r]+/", ' ', $txt);
	$txt = preg_replace("/ *\n[ \n]*/", "\n", $txt);
	$txt = trim($txt);
	if ($max > 0 && mb_strlen($txt, 'UTF-8') > $max) $txt = mb_substr($txt, 0, $max, 'UTF-8')."\n[...]";
	return $txt;
}

/* Mensaje seguro para el cliente: sin HTML, sin SQL, sin rutas, acotado. */
function mcp_safe_msg($s, $max = 300) {
	$s = mcp_utf8((string)$s);
	$s = preg_replace('#<pre>.*?</pre>#is', '', $s);
	$s = html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8');
	$s = preg_replace('#\b(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b.{0,400}#is', '', $s);
	$s = preg_replace('#(/[A-Za-z0-9_.-]+){2,}\.php#', '', $s);
	$s = trim(preg_replace('/\s+/', ' ', $s));
	if (mb_strlen($s, 'UTF-8') > $max) $s = mb_substr($s, 0, $max, 'UTF-8').'...';
	return $s;
}

/* -------------------------------------------------------------- aleatorios */

function mcp_b64url($bin) { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function mcp_random($bytes = 32) { return mcp_b64url(random_bytes($bytes)); }
function mcp_hash($token) { return hash('sha256', $token); }
function mcp_now() { return date('Y-m-d H:i:s'); }
function mcp_dt($ts) { return date('Y-m-d H:i:s', $ts); }

/* ------------------------------------------------------------- validación */

function mcp_is_ident($s, $max = 64) {
	return is_string($s) && strlen($s) <= $max && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $s);
}

/* Valor que va a acabar en SQL construido por RAD. RAD escapa la comilla simple
 * pero no siempre la barra invertida (R5): se rechaza siempre la barra, NUL y
 * los caracteres de control salvo tabulador y saltos de línea. */
function mcp_value_ok($s) {
	if (!is_string($s)) return true;
	if (strpos($s, '\\') !== false) return false;
	if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $s)) return false;
	return true;
}

/* Clave primaria: RAD la mete entre comillas sin escapar y a veces con urldecode. */
function mcp_key_ok($s) {
	if (!is_string($s) && !is_int($s)) return false;
	$s = (string)$s;
	if ($s === '' || strlen($s) > 255) return false;
	return !preg_match('/[\'"\\\\%\x00-\x1F\x7F]/', $s);
}

function mcp_module_blocked($dir, $file) {
	$id = $dir.'/'.$file;
	foreach ((array)mcp_cfg('blocked_modules') as $pat) {
		if ($pat === $dir || $pat === $id || fnmatch($pat, $id)) return true;
	}
	return false;
}

function mcp_field_blocked($table, $field) {
	$id = strtolower($table.'.'.$field);
	foreach ((array)mcp_cfg('blocked_fields') as $pat) {
		if (fnmatch(strtolower($pat), $id)) return true;
	}
	return false;
}

function mcp_field_readonly($table, $field) {
	$id = strtolower($table.'.'.$field);
	foreach ((array)mcp_cfg('readonly_fields') as $pat) {
		if (fnmatch(strtolower($pat), $id)) return true;
	}
	return false;
}

/* ------------------------------------------------------------------- URLs */

function mcp_public_base() {
	$u = (string)mcp_cfg('public_url');
	if ($u === '' && defined('_DEF_URL')) $u = _DEF_URL;
	if ($u === '') $u = 'https://'.$_SERVER['HTTP_HOST'].'/';
	if (substr($u, -1) !== '/') $u .= '/';
	return $u;
}
function mcp_url($file) { return mcp_public_base().'modules/'.MCP_MODDIR.'/'.$file; }
function mcp_endpoint_url() { return mcp_url('mcp.php'); }
function mcp_issuer() { return mcp_url('oauth.php'); }
function mcp_rad_url($query = '') { return mcp_public_base().'index.php'.($query !== '' ? '?'.$query : ''); }

/* IP del cliente, como la ve RAD (REMOTE_ADDR) salvo proxy de confianza. */
function mcp_client_ip($server, $headers) {
	$ip = isset($server['REMOTE_ADDR']) ? $server['REMOTE_ADDR'] : '';
	$h = (string)mcp_cfg('client_ip_header');
	if ($h !== '' && in_array($ip, (array)mcp_cfg('trusted_proxies'), true)) {
		foreach ($headers as $k => $v) {
			if (strcasecmp($k, $h) === 0) {
				$v = trim(explode(',', $v)[0]);
				if (filter_var($v, FILTER_VALIDATE_IP)) return $v;
			}
		}
	}
	return $ip;
}

function mcp_request_headers() {
	$h = function_exists('getallheaders') ? getallheaders() : array();
	if (!$h) {
		foreach ($_SERVER as $k => $v) if (strncmp($k, 'HTTP_', 5) === 0) $h[str_replace('_', '-', substr($k, 5))] = $v;
	}
	return is_array($h) ? $h : array();
}
function mcp_header($headers, $name) {
	foreach ($headers as $k => $v) if (strcasecmp($k, $name) === 0) return $v;
	return '';
}

/* ------------------------------------------------- arranque de RAD (boot) */

/* Manejador de sesión en memoria: no lee ni escribe ficheros ni cookies. */
class McpMemSession implements SessionHandlerInterface {
	public function open($p, $n) { return true; }
	public function close() { return true; }
	public function read($id) { return ''; }
	public function write($id, $d) { return true; }
	public function destroy($id) { return true; }
	public function gc($l) { return true; }
}

/*
 * Prepara el proceso para incluir mainfile.php como una petición limpia:
 * - superglobales vacías (nada del cliente llega a las globals de RAD: R3, R4, R7, R8);
 * - $_SERVER reducido a una lista blanca;
 * - sesión en memoria ya arrancada (RAD no abre ni crea la sesión del navegador);
 * - directorio de trabajo = docroot y PHP_SELF = index.php de RAD.
 * Después, el punto de entrada hace `include MCP_DOCROOT.'/mainfile.php';`
 * en su ámbito global y llama a mcp_boot_done().
 */
function mcp_boot_prepare($remote_ip = null) {
	$keep = array('HTTP_HOST', 'SERVER_NAME', 'SERVER_PORT', 'SERVER_ADDR', 'REQUEST_METHOD',
		'DOCUMENT_ROOT', 'SERVER_PROTOCOL', 'REQUEST_TIME', 'REQUEST_TIME_FLOAT', 'GATEWAY_INTERFACE',
		'SERVER_SOFTWARE', 'PATH');
	$srv = array();
	foreach ($keep as $k) if (isset($_SERVER[$k])) $srv[$k] = $_SERVER[$k];
	$srv['REMOTE_ADDR'] = $remote_ip !== null ? $remote_ip : (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
	$srv['HTTP_USER_AGENT'] = 'RAD-MCP/'.MCP_VERSION;
	$base = parse_url(mcp_public_base(), PHP_URL_PATH);
	if (!$base) $base = '/';
	$srv['SCRIPT_NAME'] = $base.'index.php';
	$srv['PHP_SELF'] = $base.'index.php';
	$srv['SCRIPT_FILENAME'] = MCP_DOCROOT.'/index.php';
	$srv['REQUEST_URI'] = $base.'index.php';
	$_SERVER = $srv;
	$_GET = array(); $_POST = array(); $_REQUEST = array(); $_COOKIE = array(); $_FILES = array(); $_ENV = array();

	ini_set('session.use_cookies', '0');
	ini_set('session.use_only_cookies', '1');
	ini_set('session.use_trans_sid', '0');
	ini_set('session.serialize_handler', 'php_serialize');
	session_set_save_handler(new McpMemSession(), false);
	session_id('mcp'.bin2hex(random_bytes(12)));
	@session_start();
	$_SESSION = array();

	chdir(MCP_DOCROOT);
	set_include_path('.'.PATH_SEPARATOR.get_include_path());
	$GLOBALS['PHP_SELF'] = $srv['PHP_SELF'];
	$GLOBALS['nologin'] = 'x';   // config.php no pinta la pantalla de login
	$GLOBALS['RAD_cfg'] = '';
	ob_start();
}

/* Tras incluir mainfile: descarta lo que RAD haya pintado y sus cabeceras. */
function mcp_boot_done() {
	while (ob_get_level() > 0) ob_end_clean();
	if (!headers_sent()) {
		header_remove();
	}
	error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED & ~E_STRICT);
	ini_set('display_errors', '0');
	if (empty($GLOBALS['RAD_dbi']) || !($GLOBALS['RAD_dbi'] instanceof mysqli)) {
		mcp_fail_plain(503, 'RAD MCP: la base de datos de RAD no está disponible (solo se admite _DEF_dbtype MySQLI).');
	}
	mysqli_report(MYSQLI_REPORT_OFF);
}

function mcp_fail_plain($code, $msg) {
	while (ob_get_level() > 0) ob_end_clean();
	if (!headers_sent()) { header_remove(); http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); }
	echo $msg;
	exit;
}

function mcp_send_json($code, $data, $extra_headers = array()) {
	while (ob_get_level() > 0) ob_end_clean();
	if (!headers_sent()) {
		header_remove();
		http_response_code($code);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		foreach ($extra_headers as $h) header($h);
	}
	echo mcp_json($data);
	exit;
}
