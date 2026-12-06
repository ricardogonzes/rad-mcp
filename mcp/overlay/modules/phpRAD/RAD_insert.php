<?php
/* Overlay MCP: RAD_insert.php real entre dos comprobaciones del MCP. */
if (!defined('MCP_WORKER')) { http_response_code(404); exit; }
mcpw_hook('before_insert');
include MCP_DOCROOT.'/modules/phpRAD/RAD_insert.php';
mcpw_hook('after_insert');
