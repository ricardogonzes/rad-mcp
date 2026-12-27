<?php
/*
 * RAD MCP - instalación y diagnóstico (solo administradores).
 * index.php?V_dir=mcp&V_mod=install
 *
 * "Instalar / actualizar" crea las tablas mcp_* (si no existen), genera el
 * secreto del ejecutor y da de alta en la tabla modulos las entradas de menú:
 *   Mi Escritorio → Tokens MCP   (mcp/mistokens)
 *   Administración → MCP         (mcp/admin)
 *   mcp/authorize                (oculta: consentimiento OAuth)
 * No toca ningún fichero de RAD.
 */
if (!defined('MCP_RAD')) define('MCP_RAD', 1);
require_once __DIR__.'/lib/common.php';
require_once __DIR__.'/lib/store.php';
require_once __DIR__.'/lib/session.php';
require_once __DIR__.'/lib/auth.php';
require_once __DIR__.'/lib/workerclient.php';
require_once __DIR__.'/lib/page.php';
mcp_page_guard();
mcp_page_install();

function mcp_install_menu_rows() {
	global $RAD_dbi;
	$T = mcp_const('_DBT_MODULES', 'modulos');
	$grp = function ($dir, $file, $def) use ($T) {
		$r = mcp_one("SELECT grupomenu, perfiles FROM `$T` WHERE directorio=? AND fichero=? AND grupomenu<>'' AND grupomenu IS NOT NULL ORDER BY visible DESC LIMIT 1", 'ss', array($dir, $file));
		return $r ? $r : array('grupomenu' => $def, 'perfiles' => '');
	};
	$adm = $grp('admin', 'usuarios', 'Administracion');
	$desk = $grp('coremods', 'usercontrol', 'Mi Escritorio');
	$rows = array(
		// Mismos perfiles que "Mi Escritorio → Datos Usuario" (coremods/usercontrol).
		array('mistokens', $desk['grupomenu'], 'Tokens MCP', 1, (string)$desk['perfiles'], $desk['perfiles'] != '' ? '0' : '', 50, 'Conector MCP: tokens personales y conexiones OAuth del usuario'),
		// Sin perfiles: tiene que abrirse antes de iniciar sesión (la propia página manda al login).
		array('authorize', '', '', 0, '', '', 0, 'Conector MCP: consentimiento OAuth (no se muestra en el menú)'),
		array('admin', $adm['grupomenu'], 'MCP', 1, $adm['perfiles'] !== '' ? $adm['perfiles'] : ',sys,', '0', 20, 'Conector MCP: tokens, clientes OAuth y auditoría'),
	);
	$done = array();
	foreach ($rows as $r) {
		$ex = mcp_one("SELECT idmodulo FROM `$T` WHERE directorio=? AND fichero=?", 'ss', array(MCP_MODDIR, $r[0]));
		if ($ex) { $done[] = MCP_MODDIR.'/'.$r[0].' ya existía (#'.$ex['idmodulo'].')'; continue; }
		// sql_query de RAD: el alta queda en el log de RAD con el administrador.
		$sql = "INSERT INTO `$T` (directorio, fichero, grupomenu, literalmenu, activo, visible, perfiles, publico, orden, observaciones) VALUES ("
			.converttosql(MCP_MODDIR).", ".converttosql($r[0]).", ".converttosql($r[1]).", ".converttosql($r[2]).", '1', '".(int)$r[3]."', "
			.converttosql($r[4]).", ".converttosql($r[5]).", '".(int)$r[6]."', ".converttosql($r[7]).")";
		sql_query($sql, $RAD_dbi);
		$done[] = MCP_MODDIR.'/'.$r[0].' dado de alta';
	}
	return $done;
}

function mcp_page_install() {
	global $RAD_dbi;
	mcp_page_open('Conector MCP: instalación y diagnóstico');
	if (!is_admin()) { mcp_page_msg('Solo para administradores.', false); mcp_page_close(); return; }
	$self = 'index.php?V_dir='.MCP_MODDIR.'&V_mod=install';
	$me = base64_decode(getSessionVar('SESSION_user'));

	if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mcp_action'])) {
		if (!mcp_csrf_ok()) mcp_page_msg('Formulario caducado.', false);
		elseif ($_POST['mcp_action'] === 'install') {
			$ok = true;
			foreach (mcp_schema_sql() as $t => $sql) { if (!mcp_db()->query($sql)) { $ok = false; mcp_page_msg('Error creando '.$t.': '.mcp_db()->error, false); } }
			if ($ok) {
				mcp_worker_secret();
				mcp_setting_set('installed_version', MCP_VERSION);
				mcp_setting_set('installed_at', mcp_now().' por '.$me);
				foreach (mcp_install_menu_rows() as $m) mcp_page_msg($m);
				mcp_page_msg('Instalación completada.');
			}
		} elseif ($_POST['mcp_action'] === 'rotate' && mcp_tables_installed()) {
			mcp_setting_set('worker_secret', bin2hex(random_bytes(32)));
			mcp_page_msg('Secreto del ejecutor regenerado.');
		} elseif ($_POST['mcp_action'] === 'uninstall') {
			if ((string)$_POST['mcp_confirm'] !== 'DESINSTALAR') mcp_page_msg('Escribe DESINSTALAR para confirmar.', false);
			else {
				$T = mcp_const('_DBT_MODULES', 'modulos');
				sql_query("DELETE FROM `$T` WHERE directorio=".converttosql(MCP_MODDIR), $RAD_dbi);
				foreach (array_keys(mcp_schema_sql()) as $t) mcp_db()->query("DROP TABLE IF EXISTS `$t`");
				mcp_page_msg('Desinstalado: tablas mcp_* borradas (todos los tokens quedan anulados) y entradas de menú eliminadas. Ya puedes borrar la carpeta modules/'.MCP_MODDIR.'.');
			}
		}
	}

	$inst = mcp_tables_installed();
	$chk = array();
	$chk[] = array('PHP '.PHP_VERSION, version_compare(PHP_VERSION, '7.0', '>='));   // RAD 2.x: PHP 7; RAD 3.x: PHP 8
	$chk[] = array('mysqli + mysqlnd', class_exists('mysqli') && function_exists('mysqli_fetch_all'));
	$chk[] = array('Conexión de RAD es mysqli (_DEF_dbtype MySQLI)', $RAD_dbi instanceof mysqli);
	$chk[] = array('curl (opcional; si no, se usa file_get_contents)', function_exists('curl_init'));
	$chk[] = array('random_bytes', function_exists('random_bytes'));
	$chk[] = array('Carpeta overlay/ del módulo', is_file(MCP_DIR.'/overlay/modules/phpRAD/RAD_sql.php'));
	$chk[] = array('Tablas mcp_* creadas', $inst);
	$chk[] = array('Secreto del ejecutor', $inst && mcp_worker_secret());   // install.sql no lo trae: se genera aquí o en la primera llamada
	$T = mcp_const('_DBT_MODULES', 'modulos');
	$rows = mcp_all("SELECT idmodulo, fichero FROM `$T` WHERE directorio=?", 's', array(MCP_MODDIR));
	$chk[] = array('Entradas en modulos ('.count($rows).'/3)', count($rows) >= 3);

	$ping = null;
	if ($inst && mcp_setting('worker_secret')) {
		$row = mcp_current_user();
		$ip = mcp_client_ip($_SERVER, mcp_request_headers());
		if ($row) {
			$r = mcp_worker_call(array('action' => 'ping', 'idmod' => 0, 'args' => array()),
				array('session' => mcp_build_session($row), 'ip' => $ip, 'usuario' => $row[mcp_const('_DBF_U_USER', 'usuario')]));
			$ping = $r;
			$chk[] = array('Ejecutor interno ('.mcp_worker_url().')', !empty($r['ok']));
			if (!empty($r['ok'])) $chk[] = array('El ejecutor ve tu IP real ('.mcp_h($r['result']['remote_addr']).')', $r['result']['remote_addr'] === $ip);
		}
	}

	echo "<h3>Comprobaciones</h3><table><tbody>";
	foreach ($chk as $c) echo "<tr><td>".mcp_h($c[0])."</td><td class='".($c[1] ? 'mcp-ok' : 'mcp-bad')."'>".($c[1] ? 'OK' : 'NO')."</td></tr>";
	echo "</tbody></table>";
	if ($ping && empty($ping['ok'])) mcp_page_msg('El ejecutor no responde: '.$ping['error'].' Revisa worker_url en config.mcp.local.php.', false);

	echo "<h3>Direcciones</h3><table><tbody>"
		."<tr><td>Endpoint MCP (URL para Claude)</td><td><code>".mcp_h(mcp_endpoint_url())."</code></td></tr>"
		."<tr><td>Emisor OAuth</td><td><code>".mcp_h(mcp_issuer())."</code></td></tr>"
		."<tr><td>Metadatos</td><td><a target='_blank' href='".mcp_h(mcp_issuer())."/.well-known/oauth-protected-resource'>recurso</a> · "
		."<a target='_blank' href='".mcp_h(mcp_issuer())."/.well-known/oauth-authorization-server'>servidor</a></td></tr>"
		."<tr><td>Versión</td><td>".MCP_VERSION.($inst ? ' (instalada: '.mcp_h(mcp_setting('installed_version')).', '.mcp_h(mcp_setting('installed_at')).')' : '')."</td></tr>"
		."</tbody></table>";

	$cfg = mcp_cfg();
	echo "<h3>Configuración</h3><p><small>Por defecto en <code>modules/".MCP_MODDIR."/config.mcp.php</code>; cambios en <code>config.mcp.local.php</code>.</small></p><table><tbody>";
	foreach (array('enabled', 'oauth_enabled', 'oauth_dcr_enabled', 'check_ip', 'allowed_profiles', 'token_max_days', 'access_token_ttl', 'blocked_modules', 'blocked_fields', 'readonly_fields', 'rate', 'dev_enabled', 'dev_denied_dirs', 'dev_denied_tables', 'dev_noalter_tables') as $k) {
		$v = $cfg[$k];
		echo "<tr><td>".mcp_h($k)."</td><td><code>".mcp_h(is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : var_export($v, true))."</code></td></tr>";
	}
	echo "</tbody></table>";

	echo "<h3>Acciones</h3><form method='post' action='".mcp_h($self)."'>".mcp_csrf_field()
		."<button name='mcp_action' value='install'>".($inst ? 'Actualizar instalación' : 'Instalar')."</button> ";
	if ($inst) echo "<button name='mcp_action' value='rotate' class='secondary' onclick=\"return confirm('¿Regenerar el secreto interno?')\">Regenerar secreto interno</button>";
	echo "</form>";
	if ($inst) {
		echo "<details><summary>Desinstalar</summary><form method='post' action='".mcp_h($self)."'>".mcp_csrf_field()
			."<p>Borra las tablas mcp_* (anula todos los tokens) y las entradas de menú. No borra ficheros.</p>"
			."<label>Escribe DESINSTALAR <input name='mcp_confirm'></label><button name='mcp_action' value='uninstall'>Desinstalar</button></form></details>";
		echo "<p><a href='index.php?V_dir=".MCP_MODDIR."&V_mod=admin'>Ir a la administración del MCP</a> · "
			."<a href='index.php?V_dir=".MCP_MODDIR."&V_mod=mistokens'>Mis tokens</a></p>";
	}
	mcp_page_close();
}
