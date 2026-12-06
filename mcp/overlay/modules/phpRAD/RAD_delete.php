<?php
/* Overlay MCP: RAD_delete.php real entre dos comprobaciones del MCP. */
if (!defined('MCP_WORKER')) { http_response_code(404); exit; }
mcpw_hook('before_delete');
include MCP_DOCROOT.'/modules/phpRAD/RAD_delete.php';
mcpw_hook('after_delete');
