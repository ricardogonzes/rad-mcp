<?php
/*
 * Configuración por defecto del módulo MCP de RAD.
 *
 * NO edites este fichero: crea config.mcp.local.php en esta misma carpeta
 * devolviendo solo las claves que quieras cambiar, por ejemplo:
 *
 *   <?php return array('token_max_days' => 30, 'check_ip' => 'call');
 *
 * Los secretos (clave HMAC del ejecutor) no están aquí: los genera el
 * instalador y se guardan en la tabla mcp_settings.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

return array(
	// Interruptor general. Con false, mcp.php y oauth.php responden 503.
	'enabled' => true,

	// URL pública de RAD (con / final). Vacío = _DEF_URL de config.php.
	'public_url' => '',

	// Cómo llama mcp.php a worker.php (petición local firmada con HMAC).
	// Vacío = 127.0.0.1 con el esquema y puerto de la petición + la ruta de RAD (p. ej. http://127.0.0.1:8080).
	// Solo esquema, host y puerto: la ruta se añade sola. La cabecera Host es la del host público.
	'worker_url' => '',
	'worker_timeout' => 60,
	// IP desde las que se acepta worker.php (además de la firma HMAC).
	'worker_allowed_ips' => array('127.0.0.1', '::1'),

	// Tokens personales (página "Mi Escritorio → Tokens MCP").
	'token_default_days' => 90,
	'token_max_days' => 365,
	// OAuth (claude.ai, Claude Code con /mcp).
	'oauth_enabled' => true,
	'oauth_dcr_enabled' => true,        // registro dinámico de clientes (RFC 7591)
	'access_token_ttl' => 3600,         // segundos
	'refresh_token_days' => 30,
	'auth_code_ttl' => 300,             // segundos
	// Hosts de redirect_uri admitidos en el registro dinámico. Vacío = cualquier https
	// y http://localhost / 127.0.0.1 (lo que usan claude.ai y Claude Code).
	'oauth_redirect_hosts' => array(),

	// Perfiles de RAD que pueden usar el MCP (crear tokens, autorizar clientes, llamar).
	// Vacío = todos los usuarios. Los administradores siempre pueden.
	'allowed_profiles' => array(),

	// Comprobación de IPpermitidas/IPdenegadas del usuario:
	// 'issue' = al emitir el token, 'call' = en cada llamada, 'both' = las dos.
	'check_ip' => 'both',

	// Límites de frecuencia.
	'rate' => array(
		'calls_per_minute' => 120,      // por usuario
		'calls_per_hour' => 1000,       // por usuario
		'writes_per_minute' => 60,      // create/update/delete y dev_* que escriben, por usuario
		'auth_failures_per_hour' => 20, // tokens erróneos por IP
		'oauth_per_hour' => 60,         // register/token/authorize por IP
	),

	// Módulos que el MCP nunca expone, aunque el usuario sea admin.
	// Formato "directorio/fichero" con comodines (fnmatch).
	'blocked_modules' => array(
		'utilsdev/*',       // terminal, gestor de ficheros, tablas, idiomas...
		'phpDBAdmin/*',
		'phpGenRAD/*',      // generador de código
		'phpRAD/*',
		'admin/bloques',
		// admin/modulos (menú y permisos de los módulos) sí está disponible; para vetarlo, añádelo aquí.
		'coremods/*',       // login, cambio de clave, salir
		'mcp/*',            // el propio módulo (tokens)
	),
	// Campos que nunca se leen ni se escriben: "tabla.campo" (comodines admitidos).
	// Además se ocultan siempre los campos de tipo crypt/md5/password.
	'blocked_fields' => array(
		'usuarios.clave',
		'*.clave',
		'*.password',
		'*.poppassword',
		'estadisticas.sesion',   // id de sesión PHP (RAD admite PHPSESSID por URL)
		'*.phpsessid',
		'*.token',
		'*.api_key',
		'*.apikey',
		'*.secret',
		'*.secretcode',      // 2FA de RAD 3 (usuarios.secretcode / mailcode)
		'*.mailcode',
	),
	// Campos que el MCP puede leer pero nunca escribir, aunque el usuario pueda
	// hacerlo en la web: los que cambian permisos o el acceso de un usuario.
	'readonly_fields' => array(
		'usuarios.admin',
		'usuarios.perfil',
		'usuarios.activo',
		'usuarios.usuario',
		'usuarios.IPpermitidas',
		'usuarios.IPdenegadas',
		'usuarios.numfallos',
		'usuarios.fechafallo',
		'usuarios.fechacambioclave',
		'usuarios.dobleaut',   // 2FA: activarlo o quitarlo, y el email al que llega el código
		'usuarios.email',
		'usuariosperfiles.*',
		'perfilesmodulos.*',
		'usuariosmodulos.*',
		'perfiles.perfil',
	),

	// Generador por MCP: crear tablas y crear o modificar módulos con phpGenRAD.
	// Activado por defecto, pero solo lo usa quien además tenga las otras dos llaves:
	// que RAD le deje abrir el Generador (phpGenRAD/indexRAD) y que marque "crear y
	// modificar módulos" (permiso rad.dev) al crear el token o al autorizar a Claude.
	// Con false desaparece para todos (herramientas, casilla y permiso rad.dev).
	'dev_enabled' => true,
	// Carpetas de modules/ que el MCP nunca toca (núcleo de RAD y librerías).
	// Fuera de ellas solo modifica módulos generados (RAD 2: con .prj.php; RAD 3: cabecera del generador).
	'dev_denied_dirs' => array('admin', 'barcode', 'c3', 'contents', 'coremods', 'd3', 'dompdf', 'mcp', 'phpDBAdmin',
		'phpGenRAD', 'phpRAD', 'phpmailer', 'PHPExcel', 'signature', 'test', 'utilsdev', 'RADTEST', 'images', 'themes'),
	// Tablas sobre las que no se generan módulos ni se añaden columnas (comodines admitidos).
	'dev_denied_tables' => array('usuarios*', 'perfiles*', 'modulos*', 'usuariosperfiles', 'usuariosmodulos', 'perfilesmodulos',
		'bloques', 'estadisticas', 'mcp_*', 'articulos*', 'wwwsqldesigner'),
	// Tablas de consulta: se pueden usar en módulos y listas, pero no se les añaden columnas.
	'dev_noalter_tables' => array('paises', 'provincias', 'municipios', 'codpostales'),
	// Versiones anteriores de cada módulo que se guardan (tabla mcp_devhistory).
	'dev_history_keep' => 20,

	// Paginación y tamaños.
	'default_rows' => 25,
	'max_rows' => 200,
	'export_max_rows' => 5000,
	'subrecords_rows' => 10,        // filas de cada sub-listado en get_record
	'max_value_length' => 65535,
	'view_max_chars' => 20000,      // texto devuelto por view_module
	// get_file: ficheros adjuntos de los registros. El resultado de una herramienta no puede pasar de ~1 MB:
	// las imágenes se reducen y los textos largos se devuelven por trozos. Los PDF necesitan poppler-utils
	// (pdftotext para el texto, pdftoppm para ver páginas como imagen).
	'files' => array(
		'enabled' => true,
		'max_bytes' => 26214400,        // ficheros más grandes no se leen (25 MB)
		'max_chars' => 100000,          // texto por llamada (luego next_offset)
		'image_max_px' => 1568,         // lado mayor de las imágenes que se envían
		'pdf_max_pages' => 5,           // páginas como imagen por llamada
		'pdf_dpi' => 110,
		'result_max_bytes' => 900000,
		'tool_timeout' => 20,           // segundos para pdftotext/pdftoppm
		// Subir ficheros (put_file / remove_file): mismos permisos que modificar el registro en la web.
		'upload' => true,
		'upload_max_bytes' => 10485760, // 10 MB por fichero (en base64 la petición ocupa un tercio más)
		'upload_url' => true,           // put_file puede descargar de una URL https pública (nunca de la red interna)
		'url_timeout' => 30,            // segundos para descargar una URL
	),

	// Auditoría (tabla mcp_audit).
	'audit_retention_days' => 180,
);
