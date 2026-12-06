<?php
/*
 * RAD MCP - Mi Escritorio → Tokens MCP.
 * Cada usuario crea y revoca sus tokens personales y ve (y revoca) las
 * conexiones OAuth que ha autorizado. El token solo se muestra al crearlo.
 */
if (!defined('MCP_RAD')) define('MCP_RAD', 1);
require_once __DIR__.'/lib/common.php';
require_once __DIR__.'/lib/store.php';
require_once __DIR__.'/lib/session.php';
require_once __DIR__.'/lib/auth.php';
require_once __DIR__.'/lib/page.php';
mcp_page_guard();
mcp_page_mistokens();

function mcp_page_mistokens() {
	mcp_page_open('Tokens MCP');
	if (!is_user()) { mcp_page_msg('Inicia sesión para gestionar tus tokens.', false); mcp_page_close(); return; }
	if (!mcp_tables_installed()) { mcp_page_msg('El módulo MCP no está instalado. Pide a un administrador que lo instale.', false); mcp_page_close(); return; }
	$row = mcp_current_user();
	if (!$row) { mcp_page_msg('Usuario no encontrado.', false); mcp_page_close(); return; }
	$F_IDU = mcp_const('_DBF_U_IDUSER', 'idusuario'); $F_USER = mcp_const('_DBF_U_USER', 'usuario');
	$idu = (int)$row[$F_IDU]; $usuario = $row[$F_USER];
	$allowed = mcp_user_allowed_profiles(getSessionVar('SESSION_profiles'), is_admin());
	$ip = mcp_client_ip($_SERVER, mcp_request_headers());
	$self = 'index.php?V_dir='.MCP_MODDIR.'&V_mod=mistokens';
	$new = null;

	if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mcp_action'])) {
		if (!mcp_csrf_ok()) mcp_page_msg('Formulario caducado: vuelve a intentarlo.', false);
		elseif ($_POST['mcp_action'] === 'create') {
			$why = mcp_user_check($row, $ip, in_array(mcp_cfg('check_ip'), array('issue', 'both'), true));
			if (!$allowed) $why = 'Tu perfil no tiene acceso al conector MCP.';
			$name = trim(strip_tags((string)(isset($_POST['mcp_name']) ? $_POST['mcp_name'] : '')));
			if ($name === '') $name = 'Token '.date('Y-m-d');
			$days = (int)(isset($_POST['mcp_days']) ? $_POST['mcp_days'] : mcp_cfg('token_default_days', 90));
			$scope = !empty($_POST['mcp_write']) ? 'rad.read rad.write' : 'rad.read';
		if (!empty($_POST['mcp_dev']) && mcp_dev_user_allowed()) $scope .= ' rad.dev';
			if ($why !== '') mcp_page_msg('No se puede crear el token: '.$why, false);
			else {
				$new = mcp_token_create_pat($idu, $usuario, $name, $days, $scope, $ip);
				if (!$new) mcp_page_msg('No se pudo crear el token.', false);
			}
		} elseif ($_POST['mcp_action'] === 'revoke' && isset($_POST['mcp_id'])) {
			$r = mcp_token_revoke((int)$_POST['mcp_id'], $usuario, $idu);
			mcp_page_msg($r && $r['affected'] ? 'Token revocado.' : 'No se encontró el token.', (bool)($r && $r['affected']));
		}
	}

	$url = mcp_endpoint_url();
	if ($new) {
		echo "<article><h3>Token creado</h3><p>Cópialo ahora: <strong>no se volverá a mostrar</strong>.</p>"
			."<div class='mcp-token'>".mcp_h($new)."</div>"
			."<p>Claude Code:</p><pre><code>claude mcp add --transport http rad ".mcp_h($url)." --header \"Authorization: Bearer ".mcp_h($new)."\"</code></pre></article>";
	}

	echo "<h3>Conectar desde Claude</h3>"
		."<p><strong>claude.ai</strong> (Ajustes → Conectores → Añadir conector personalizado) o <strong>Claude Code</strong> con <code>/mcp</code>: "
		."usa la URL <code>".mcp_h($url)."</code>. Claude te traerá aquí para iniciar sesión y autorizar la conexión (OAuth).</p>"
		."<p>Si prefieres un token fijo (Claude Code, scripts), créalo abajo y pásalo en la cabecera <code>Authorization: Bearer …</code>.</p>";

	if ($allowed) {
		$def = (int)mcp_cfg('token_default_days', 90); $max = (int)mcp_cfg('token_max_days', 365);
		echo "<h3>Nuevo token personal</h3><form method='post' action='".mcp_h($self)."'>".mcp_csrf_field()
			."<input type='hidden' name='mcp_action' value='create'>"
			."<label>Nombre <input name='mcp_name' maxlength='120' placeholder='p. ej. Claude Code portátil'></label>"
			."<label>Caduca en (días, máx. $max) <input type='number' name='mcp_days' min='1' max='$max' value='$def'></label>"
			."<label><input type='checkbox' name='mcp_write' value='1'> Permitir crear, modificar y borrar (si no, solo lectura)</label>"
			.(mcp_dev_user_allowed() ? "<label><input type='checkbox' name='mcp_dev' value='1'> Permitir crear y modificar módulos (tablas, Generador y menú)</label>" : '')
			."<button>Crear token</button></form>";
	} else {
		mcp_page_msg('Tu perfil no tiene acceso al conector MCP.', false);
	}

	$toks = mcp_all('SELECT * FROM mcp_tokens WHERE idusuario=? AND usuario=? ORDER BY revoked_at IS NULL DESC, created_at DESC LIMIT 100',
		'is', array($idu, $usuario));
	echo "<h3>Mis tokens y conexiones</h3>";
	if (!$toks) echo "<p>No tienes ninguno.</p>";
	else {
		echo "<table><thead><tr><th>Nombre</th><th>Tipo</th><th>Permisos</th><th>Creado</th><th>Caduca</th><th>Último uso</th><th>Estado</th><th></th></tr></thead><tbody>";
		foreach ($toks as $t) {
			$exp = $t['kind'] === 'oauth' ? $t['refresh_expires_at'] : $t['expires_at'];
			$state = $t['revoked_at'] ? 'Revocado' : (strtotime($exp) < time() ? 'Caducado' : 'Activo');
			echo "<tr><td>".mcp_h($t['name'])."<br><small><code>".mcp_h($t['token_hint'])."</code></small></td>"
				."<td>".($t['kind'] === 'pat' ? 'Personal' : 'OAuth')."</td><td>".(strpos($t['scope'], 'rad.write') !== false ? 'Lectura y escritura' : 'Solo lectura').(strpos($t['scope'], 'rad.dev') !== false ? ' + módulos' : '')."</td>"
				."<td>".mcp_h($t['created_at'])."</td><td>".mcp_h($exp)."</td>"
				."<td>".mcp_h($t['last_used_at'])."<br><small>".mcp_h($t['last_ip'])."</small></td><td>".$state."</td><td>";
			if (!$t['revoked_at']) echo "<form class='inline' method='post' action='".mcp_h($self)."'>".mcp_csrf_field()
				."<input type='hidden' name='mcp_action' value='revoke'><input type='hidden' name='mcp_id' value='".(int)$t['id']."'>"
				."<button onclick=\"return confirm('¿Revocar este acceso?')\">Revocar</button></form>";
			echo "</td></tr>";
		}
		echo "</tbody></table>";
	}
	mcp_page_close();
}
