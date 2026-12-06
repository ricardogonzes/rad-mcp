<?php
/* Overlay MCP: ejecuta el RAD_sql.php real (filtros, defaultfilter, $found) y lee las filas.
 * Los hooks .defaults.php de cada fila se incluyen aquí, en el ámbito global, como en RAD_browse.php. */
if (!defined('MCP_WORKER')) { http_response_code(404); exit; }
include MCP_DOCROOT.'/modules/phpRAD/RAD_sql.php';
if (mcpw_hook('after_sql')) {
	foreach ($GLOBALS['__MCP']['rows'] as $__mcp_i => $__mcp_row) {
		$numrow = $__mcp_i;
		$db->Record = $__mcp_row;
		foreach (mcpw_defaults_files() as $__mcp_f) { $TMP = ''; $TMP = include $__mcp_f; }
		if (is_array($db->Record)) $GLOBALS['__MCP']['rows'][$__mcp_i] = $db->Record;
	}
	mcpw_hook('after_rows');
}
