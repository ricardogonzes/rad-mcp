<?php
/* Overlay MCP: ejecuta el RAD_common.php real y después comprueba permisos y prepara la acción. */
if (!defined('MCP_WORKER')) { http_response_code(404); exit; }
include MCP_DOCROOT.'/modules/phpRAD/RAD_common.php';
mcpw_hook('after_common');
