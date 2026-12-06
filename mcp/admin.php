<?php
/*
 * RAD MCP - Administración → MCP (solo administradores de RAD).
 * Tokens de todos los usuarios (revocar uno o todos los de un usuario),
 * clientes OAuth registrados y auditoría de llamadas.
 */
if (!defined('MCP_RAD')) define('MCP_RAD', 1);
require_once __DIR__.'/lib/common.php';
require_once __DIR__.'/lib/store.php';
require_once __DIR__.'/lib/session.php';
require_once __DIR__.'/lib/auth.php';
require_once __DIR__.'/lib/page.php';
mcp_page_guard();
mcp_page_admin();

function mcp_page_admin() {
	mcp_page_open('Conector MCP');
	if (!is_admin()) { mcp_page_msg('Solo para administradores.', false); mcp_page_close(); return; }
	if (!mcp_tables_installed()) {
		echo "<p>El módulo no está instalado. <a href='index.php?V_dir=".MCP_MODDIR."&V_mod=install'>Ir al instalador</a></p>";
		mcp_page_close(); return;
	}
	$me = base64_decode(getSessionVar('SESSION_user'));
	$self = 'index.php?V_dir='.MCP_MODDIR.'&V_mod=admin';
	if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mcp_action'])) {
		if (!mcp_csrf_ok()) mcp_page_msg('Formulario caducado.', false);
		elseif ($_POST['mcp_action'] === 'revoke') {
			$r = mcp_token_revoke((int)$_POST['mcp_id'], 'admin:'.$me);
			mcp_page_msg($r && $r['affected'] ? 'Token revocado.' : 'Nada que revocar.');
		} elseif ($_POST['mcp_action'] === 'revoke_user') {
			$u = (string)$_POST['mcp_user'];
			$r = mcp_exec('UPDATE mcp_tokens SET revoked_at=?, revoked_by=? WHERE usuario=? AND revoked_at IS NULL', 'sss', array(mcp_now(), 'admin:'.$me, $u));
			mcp_page_msg('Revocados '.($r ? $r['affected'] : 0).' tokens de '.$u.'.');
		} elseif ($_POST['mcp_action'] === 'delete_client') {
			$c = (string)$_POST['mcp_client'];
			mcp_exec('UPDATE mcp_tokens SET revoked_at=?, revoked_by=? WHERE client_id=? AND revoked_at IS NULL', 'sss', array(mcp_now(), 'admin:'.$me, $c));
			mcp_exec('DELETE FROM mcp_clients WHERE client_id=?', 's', array($c));
			mcp_page_msg('Cliente eliminado y sus tokens revocados.');
		}
	}
	$fu = isset($_GET['mcp_fuser']) ? trim((string)$_GET['mcp_fuser']) : '';
	echo "<p>Endpoint: <code>".mcp_h(mcp_endpoint_url())."</code> · <a href='index.php?V_dir=".MCP_MODDIR."&V_mod=install'>Instalación y diagnóstico</a></p>";
	echo "<form method='get' action='index.php'><input type='hidden' name='V_dir' value='".MCP_MODDIR."'><input type='hidden' name='V_mod' value='admin'>"
		."<label>Filtrar por usuario <input name='mcp_fuser' value='".mcp_h($fu)."'></label><button>Filtrar</button></form>";

	$where = $fu !== '' ? 'WHERE usuario=?' : ''; $types = $fu !== '' ? 's' : ''; $par = $fu !== '' ? array($fu) : array();
	$toks = mcp_all("SELECT * FROM mcp_tokens $where ORDER BY revoked_at IS NULL DESC, created_at DESC LIMIT 300", $types, $par);
	echo "<h3>Tokens</h3><table><thead><tr><th>Usuario</th><th>Nombre</th><th>Tipo</th><th>Permisos</th><th>Creado</th><th>Caduca</th><th>Último uso</th><th>Estado</th><th></th></tr></thead><tbody>";
	$users = array();
	foreach ($toks as $t) {
		$exp = $t['kind'] === 'oauth' ? $t['refresh_expires_at'] : $t['expires_at'];
		$state = $t['revoked_at'] ? 'Revocado ('.mcp_h($t['revoked_by']).')' : (strtotime($exp) < time() ? 'Caducado' : 'Activo');
		if (!$t['revoked_at']) $users[$t['usuario']] = true;
		echo "<tr><td>".mcp_h($t['usuario'])."</td><td>".mcp_h($t['name'])."<br><small><code>".mcp_h($t['token_hint'])."</code></small></td>"
			."<td>".($t['kind'] === 'pat' ? 'Personal' : 'OAuth')."</td><td>".mcp_h($t['scope'])."</td><td>".mcp_h($t['created_at'])."<br><small>".mcp_h($t['created_ip'])."</small></td>"
			."<td>".mcp_h($exp)."</td><td>".mcp_h($t['last_used_at'])."<br><small>".mcp_h($t['last_ip'])."</small></td><td>".$state."</td><td>";
		if (!$t['revoked_at']) echo "<form class='inline' method='post' action='".mcp_h($self)."'>".mcp_csrf_field()
			."<input type='hidden' name='mcp_action' value='revoke'><input type='hidden' name='mcp_id' value='".(int)$t['id']."'><button>Revocar</button></form>";
		echo "</td></tr>";
	}
	echo "</tbody></table>";
	if ($users) {
		echo "<form method='post' action='".mcp_h($self)."'>".mcp_csrf_field()."<input type='hidden' name='mcp_action' value='revoke_user'>"
			."<label>Revocar todos los tokens de <select name='mcp_user'>";
		foreach (array_keys($users) as $u) echo "<option>".mcp_h($u)."</option>";
		echo "</select></label><button onclick=\"return confirm('¿Revocar todos sus tokens?')\">Revocar todos</button></form>";
	}

	$cl = mcp_all('SELECT * FROM mcp_clients ORDER BY created_at DESC LIMIT 100');
	echo "<h3>Clientes OAuth registrados</h3>";
	if (!$cl) echo "<p>Ninguno.</p>";
	else {
		echo "<table><thead><tr><th>Nombre</th><th>client_id</th><th>Redirecciones</th><th>Alta</th><th>Último uso</th><th></th></tr></thead><tbody>";
		foreach ($cl as $c) {
			echo "<tr><td>".mcp_h($c['name'])."</td><td><code>".mcp_h($c['client_id'])."</code></td><td><small>".mcp_h(implode(' ', (array)json_decode($c['redirect_uris'], true)))."</small></td>"
				."<td>".mcp_h($c['created_at'])."<br><small>".mcp_h($c['created_ip'])."</small></td><td>".mcp_h($c['last_used_at'])."</td><td>"
				."<form class='inline' method='post' action='".mcp_h($self)."'>".mcp_csrf_field()."<input type='hidden' name='mcp_action' value='delete_client'>"
				."<input type='hidden' name='mcp_client' value='".mcp_h($c['client_id'])."'><button onclick=\"return confirm('¿Eliminar el cliente y revocar sus tokens?')\">Eliminar</button></form></td></tr>";
		}
		echo "</tbody></table>";
	}

	$aud = mcp_all("SELECT * FROM mcp_audit $where ORDER BY id DESC LIMIT 200", $types, $par);
	echo "<h3>Auditoría (últimas 200 llamadas)</h3><table><thead><tr><th>Fecha</th><th>Usuario</th><th>IP</th><th>Llamada</th><th>Módulo</th><th>Resultado</th><th>ms</th></tr></thead><tbody>";
	foreach ($aud as $a) {
		$cls = $a['outcome'] === 'ok' ? 'mcp-ok' : 'mcp-bad';
		echo "<tr><td>".mcp_h($a['ts'])."</td><td>".mcp_h($a['usuario'])."</td><td>".mcp_h($a['ip'])."</td>"
			."<td>".mcp_h($a['tool'] !== '' ? $a['tool'] : $a['method'])."</td><td>".mcp_h($a['module'])."</td>"
			."<td class='$cls'>".mcp_h($a['outcome']).($a['message'] !== '' ? '<br><small>'.mcp_h($a['message']).'</small>' : '')."</td><td>".(int)$a['ms']."</td></tr>";
	}
	echo "</tbody></table>";
	mcp_page_close();
}
