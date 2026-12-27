<?php
/* Overlay MCP: carga el normalRAD.php real (funciones de presentación) y sigue.
 * RAD 2.x lo incluye después de RAD_sql, cuando el MCP ya ha terminado (mcpw_hook sale);
 * RAD 3.x (RAD_modulo.php) lo incluye antes de RAD_sql, que lo necesita. */
if (!defined('MCP_WORKER')) { http_response_code(404); exit; }
mcpw_hook('theme');
include MCP_DOCROOT.'/modules/phpRAD/themesRAD/normalRAD.php';
