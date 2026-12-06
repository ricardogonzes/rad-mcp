<?php
/* Overlay MCP: el MCP no pinta pantallas; aquí ya ha recogido el resultado. */
if (!defined('MCP_WORKER')) { http_response_code(404); exit; }
mcpw_hook('render');
