<?php
/*
 * RAD MCP - ejecutor interno.
 *
 * Solo lo llama mcp.php por HTTP local (127.0.0.1), con una petición firmada con
 * HMAC. Ejecuta una acción de un usuario sobre un módulo y devuelve JSON.
 * Desde fuera responde 404 sin arrancar RAD.
 */
define('MCP_RAD', 1);
define('MCP_WORKER', 1);
require __DIR__.'/lib/common.php';
require __DIR__.'/lib/store.php';
require __DIR__.'/lib/session.php';
require __DIR__.'/lib/worker_lib.php';
require __DIR__.'/lib/worker_dev.php';

if (!in_array(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '', (array)mcp_cfg('worker_allowed_ips'), true)
	|| (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') !== 'POST') {
	http_response_code(404);
	exit;
}
$__mcp_in = json_decode((string)file_get_contents('php://input', false, null, 0, 2000000), true);
if (!is_array($__mcp_in) || !isset($__mcp_in['p'], $__mcp_in['s'])) { http_response_code(404); exit; }
$__mcp_https = (isset($_SERVER['HTTP_X_MCP_FORWARDED_PROTO']) && $_SERVER['HTTP_X_MCP_FORWARDED_PROTO'] === 'https');

mcpw_init($__mcp_in);
unset($__mcp_in);
mcp_boot_prepare('127.0.0.1');
if ($__mcp_https) { $_SERVER['HTTPS'] = 'on'; $_SERVER['SERVER_PORT'] = '443'; }
unset($__mcp_https);

include MCP_DOCROOT.'/mainfile.php';

mcpw_after_boot();
// A partir de aquí: sesión del usuario cargada y solo parámetros de control inyectados.
// El router real de RAD comprueba permisos (is_modulepermitted / is_admin / activo /
// RAD_onlyIP), evalúa los parámetros del módulo y carga su fichero.
include MCP_DOCROOT.'/modules.php';
if (in_array($GLOBALS['__MCP']['action'], array('view', 'gen_form', 'gen_write'), true)) exit;   // el resultado se recoge al terminar
mcpw_hook('render');
