<?php
/* Overlay MCP: RAD_update.php real entre dos comprobaciones del MCP. */
if (!defined('MCP_WORKER')) { http_response_code(404); exit; }
mcpw_hook('before_update');
include MCP_DOCROOT.'/modules/phpRAD/RAD_update.php';
mcpw_hook('after_update');
