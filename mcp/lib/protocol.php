<?php
/*
 * MCP sobre Streamable HTTP, modo sin estado y solo con respuestas JSON
 * (sin SSE): cada POST lleva un mensaje JSON-RPC 2.0 y recibe su respuesta.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

function mcp_protocol_versions() { return array('2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'); }

function mcp_rpc_error($id, $code, $msg) {
	return array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $msg));
}
function mcp_rpc_result($id, $result) {
	return array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result);
}

function mcp_instructions($ctx) {
	return "Conector MCP de RAD (".(defined('_DEF_SITENAME') ? _DEF_SITENAME : 'RAD')."). Actúas como el usuario de RAD '".$ctx['usuario']."', "
		."con sus perfiles y permisos: solo puedes ver y hacer lo mismo que él en la web.\n"
		."Flujo recomendado: list_modules para ver su menú; describe_module para conocer los campos, la clave y las acciones permitidas; "
		."search para buscar (filtros como el buscador de RAD: =, LIKE contiene, BEGIN, BETWEEN...) y get_record para ver una ficha con sus sub-listados. "
		."Para escribir: create_record, update_record (solo los campos que cambian) y delete_record; confirma con la persona antes de borrar o modificar. "
		."Fechas en formato AAAA-MM-DD [HH:MM:SS]. En listas (plist/plistdb) se guarda el value que devuelve list_values; los campos *__label son el texto visible. "
		."Los módulos kind=page (informes, gráficos) se leen con view_module."
		.(mcp_file_cfg('enabled', true) ? " Los ficheros adjuntos (campos *__files de get_record) se leen con get_file".(mcp_upload_on() ? "; put_file los sube (texto que escribas, base64 o una URL https) y remove_file los quita." : ".") : "")
		.(mcp_can_dev($ctx) ? "\nGenerador (dev_*): dev_schema para ver tablas, perfiles y grupos del menú; dev_create_table/dev_add_columns para crear tablas o añadir columnas; "
			."dev_generate_module crea un módulo CRUD con phpGenRAD y su entrada de menú; dev_get_module y dev_update_module lo modifican (se guarda la versión anterior, dev_restore_module la recupera); "
			."dev_update_menu cambia la entrada de menú. Propón el diseño (tabla, campos, listas, menú) y confírmalo con la persona antes de crear o modificar." : '');
}

function mcp_handle_message($msg, $ctx, &$audit) {
	if (!is_array($msg) || !isset($msg['jsonrpc']) || $msg['jsonrpc'] !== '2.0' || !isset($msg['method']) || !is_string($msg['method'])) {
		if (is_array($msg) && (isset($msg['result']) || isset($msg['error']))) return null; // respuesta del cliente: se ignora
		return mcp_rpc_error(isset($msg['id']) ? $msg['id'] : null, -32600, 'Invalid Request');
	}
	$is_notif = !array_key_exists('id', $msg);
	$id = $is_notif ? null : $msg['id'];
	if (!$is_notif && !is_string($id) && !is_int($id)) return mcp_rpc_error(null, -32600, 'Invalid Request');
	$m = $msg['method'];
	$params = isset($msg['params']) && is_array($msg['params']) ? $msg['params'] : array();
	if ($is_notif || strpos($m, 'notifications/') === 0) return null;
	$audit['method'] = $m;

	switch ($m) {
		case 'initialize':
			$want = isset($params['protocolVersion']) ? (string)$params['protocolVersion'] : '';
			$v = in_array($want, mcp_protocol_versions(), true) ? $want : mcp_protocol_versions()[0];
			return mcp_rpc_result($id, array(
				'protocolVersion' => $v,
				'capabilities' => array('tools' => array('listChanged' => false), 'resources' => array('listChanged' => false, 'subscribe' => false)),
				'serverInfo' => array('name' => 'rad-mcp', 'title' => 'RAD'.(defined('_DEF_SITENAME') && strcasecmp(trim(_DEF_SITENAME), 'RAD') !== 0 ? ' - '._DEF_SITENAME : ''), 'version' => MCP_VERSION),
				'instructions' => mcp_instructions($ctx),
			));
		case 'ping':
			return mcp_rpc_result($id, new stdClass());
		case 'tools/list':
			return mcp_rpc_result($id, array('tools' => mcp_tools_list($ctx)));
		case 'tools/call':
			$name = isset($params['name']) ? (string)$params['name'] : '';
			$args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array();
			$audit['tool'] = $name;
			if (in_array($name, mcp_write_tools(), true) || in_array($name, mcp_dev_write_tools(), true)) {
				$w = mcp_cfg('rate');
				if (mcp_rate_hit('w:'.$ctx['usuario'], (int)$w['writes_per_minute'], 60)) {
					$audit['outcome'] = 'limited';
					return mcp_rpc_result($id, mcp_tool_error('Demasiadas escrituras por minuto. Espera un poco.'));
				}
			}
			try {
				$r = mcp_tool_run($name, $args, $ctx, $audit);
				$audit['outcome'] = 'ok';
				if (isset($r['content'])) return mcp_rpc_result($id, array('content' => mcp_utf8_deep($r['content']), 'isError' => false));
				$content = array();
				if (isset($r['text'])) $content[] = array('type' => 'text', 'text' => mcp_utf8($r['text']));
				$content[] = array('type' => 'text', 'text' => mcp_json($r['data'], true));
				$res = array('content' => $content, 'isError' => false);
				if (is_array($r['data']) && array_values($r['data']) !== $r['data']) $res['structuredContent'] = mcp_utf8_deep($r['data']);
				return mcp_rpc_result($id, $res);
			} catch (McpToolError $e) {
				$audit['outcome'] = 'error';
				$audit['message'] = $e->getMessage();
				return mcp_rpc_result($id, mcp_tool_error($e->getMessage()));
			}
		case 'resources/list':
			return mcp_rpc_result($id, array('resources' => mcp_resources_list($ctx)));
		case 'resources/templates/list':
			return mcp_rpc_result($id, array('resourceTemplates' => array(array('uriTemplate' => 'rad://module/{idmod}',
				'name' => 'module', 'title' => 'Descripción de un módulo de RAD', 'mimeType' => 'application/json'))));
		case 'resources/read':
			$uri = isset($params['uri']) ? (string)$params['uri'] : '';
			$audit['tool'] = 'resource';
			try {
				$data = mcp_resource_read($uri, $ctx, $audit);
				$audit['outcome'] = 'ok';
				return mcp_rpc_result($id, array('contents' => array(array('uri' => $uri, 'mimeType' => 'application/json', 'text' => mcp_json($data, true)))));
			} catch (McpToolError $e) {
				$audit['outcome'] = 'error'; $audit['message'] = $e->getMessage();
				return mcp_rpc_error($id, -32002, $e->getMessage());
			}
		case 'prompts/list':
			return mcp_rpc_result($id, array('prompts' => array()));
		case 'logging/setLevel':
			return mcp_rpc_result($id, new stdClass());
	}
	return mcp_rpc_error($id, -32601, 'Method not found');
}

function mcp_tool_error($msg) {
	return array('content' => array(array('type' => 'text', 'text' => mcp_utf8($msg))), 'isError' => true);
}
