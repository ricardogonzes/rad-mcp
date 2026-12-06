<?php
/*
 * RAD MCP - consentimiento OAuth dentro de RAD.
 * index.php?V_dir=mcp&V_mod=authorize&mcp_req=<id>
 *
 * Llega aquí desde oauth.php/authorize. Si no hay sesión, config.php/el tema de
 * RAD piden el login web y vuelven a esta URL. El código de autorización se
 * emite siempre para el usuario de la sesión web: nunca para otro.
 */
if (!defined('MCP_RAD')) define('MCP_RAD', 1);
require_once __DIR__.'/lib/common.php';
require_once __DIR__.'/lib/store.php';
require_once __DIR__.'/lib/session.php';
require_once __DIR__.'/lib/auth.php';
require_once __DIR__.'/lib/page.php';
mcp_page_guard();
mcp_page_authorize();

function mcp_page_authorize() {
	$rid = isset($_REQUEST['mcp_req']) && is_string($_REQUEST['mcp_req']) ? $_REQUEST['mcp_req'] : '';
	if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $rid)) { mcp_page_open('Autorizar conexión'); mcp_page_msg('Petición no válida.', false); mcp_page_close(); return; }
	$req = mcp_one('SELECT * FROM mcp_oauth_req WHERE id=?', 's', array($rid));
	if (!$req || strtotime($req['expires_at']) < time()) {
		mcp_page_open('Autorizar conexión'); mcp_page_msg('La petición ha caducado. Vuelve a conectar desde Claude.', false); mcp_page_close(); return;
	}
	$client = mcp_one('SELECT * FROM mcp_clients WHERE client_id=?', 's', array($req['client_id']));
	$p = json_decode($req['params'], true);
	if (!$client || !is_array($p)) { mcp_page_open('Autorizar conexión'); mcp_page_msg('Cliente desconocido.', false); mcp_page_close(); return; }

	$back = function ($params) use ($p, $rid) {
		mcp_exec('DELETE FROM mcp_oauth_req WHERE id=?', 's', array($rid));
		$params['state'] = $p['state'];
		$params['iss'] = mcp_issuer();
		mcp_redirect_clean($p['redirect_uri'].(strpos($p['redirect_uri'], '?') === false ? '?' : '&').http_build_query($params));
	};

	if (!is_user()) {
		mcp_page_open('Autorizar conexión');
		echo "<p>Para autorizar a <strong>".mcp_h($client['name'])."</strong> tienes que iniciar sesión en RAD.</p>";
		echo "<p><a href='".mcp_h(mcp_rad_url())."' target='_blank' rel='noopener'>Inicia sesión</a> y después "
			."<a href='".mcp_h(mcp_rad_url('V_dir='.MCP_MODDIR.'&V_mod=authorize&mcp_req='.$rid))."'>vuelve a esta página</a>.</p>";
		mcp_page_close();
		return;
	}
	$row = mcp_current_user();
	$ip = mcp_client_ip($_SERVER, mcp_request_headers());
	$why = $row ? mcp_user_check($row, $ip, in_array(mcp_cfg('check_ip'), array('issue', 'both'), true)) : 'Usuario no encontrado';
	if ($why === '' && !mcp_user_allowed_profiles(getSessionVar('SESSION_profiles'), is_admin())) $why = 'Tu perfil no tiene acceso al conector MCP';

	if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mcp_decision'])) {
		if (!isset($_POST['mcp_csrf']) || !hash_equals($req['csrf'], (string)$_POST['mcp_csrf'])) {
			mcp_page_open('Autorizar conexión'); mcp_page_msg('Formulario caducado. Vuelve a conectar desde Claude.', false); mcp_page_close(); return;
		}
		if ($_POST['mcp_decision'] !== 'allow') $back(array('error' => 'access_denied', 'error_description' => 'El usuario ha rechazado la conexión'));
		if ($why !== '') $back(array('error' => 'access_denied', 'error_description' => $why));
		// Solo se concede lo que la persona marca (y rad.dev solo si RAD le deja usar el Generador).
		$scope = 'rad.read';
		if (!empty($_POST['mcp_write']) && strpos(' '.$p['scope'].' ', ' rad.write ') !== false) $scope .= ' rad.write';
		if (!empty($_POST['mcp_dev']) && strpos(' '.$p['scope'].' ', ' rad.dev ') !== false && mcp_dev_user_allowed()) $scope .= ' rad.dev';
		$code = mcp_random(32);
		$F_IDU = mcp_const('_DBF_U_IDUSER', 'idusuario'); $F_USER = mcp_const('_DBF_U_USER', 'usuario');
		mcp_exec('INSERT INTO mcp_codes (code_hash, client_id, idusuario, usuario, redirect_uri, code_challenge, scope, resource, expires_at)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', 'ssissssss', array(mcp_hash($code), $client['client_id'], (int)$row[$F_IDU], $row[$F_USER],
			$p['redirect_uri'], $p['code_challenge'], mcp_scope_norm($scope), (string)$p['resource'], mcp_dt(time() + (int)mcp_cfg('auth_code_ttl', 300))));
		$back(array('code' => $code));
	}

	mcp_page_open('Autorizar conexión con RAD');
	$host = parse_url($p['redirect_uri'], PHP_URL_HOST);
	if ($why !== '') {
		mcp_page_msg('No se puede autorizar: '.$why, false);
		echo "<form method='post' action='index.php?V_dir=".MCP_MODDIR."&V_mod=authorize'><input type='hidden' name='mcp_req' value='".mcp_h($rid)."'>"
			."<input type='hidden' name='mcp_csrf' value='".mcp_h($req['csrf'])."'><button name='mcp_decision' value='deny'>Volver</button></form>";
		mcp_page_close();
		return;
	}
	$wantWrite = strpos(' '.$p['scope'].' ', ' rad.write ') !== false;
	echo "<article><p>La aplicación <strong>".mcp_h($client['name'])."</strong> (".mcp_h($host).") quiere conectarse a RAD "
		."<strong>como tú, ".mcp_h($row[mcp_const('_DBF_U_USER', 'usuario')])."</strong>.</p>"
		."<p>Podrá ver y hacer lo mismo que tú en RAD, con tus perfiles y permisos, salvo las herramientas de administración "
		."(terminal, base de datos, editor de ficheros; el generador solo si lo marcas abajo). Todo quedará registrado con tu usuario.</p>"
		."<form method='post' action='index.php?V_dir=".MCP_MODDIR."&V_mod=authorize'>"
		."<input type='hidden' name='mcp_req' value='".mcp_h($rid)."'><input type='hidden' name='mcp_csrf' value='".mcp_h($req['csrf'])."'>"
		."<label><input type='checkbox' checked disabled> Leer datos (listar, buscar, ver fichas)</label>";
	if ($wantWrite) echo "<label><input type='checkbox' name='mcp_write' value='1' checked> Crear, modificar y borrar registros</label>";
	if (strpos(' '.$p['scope'].' ', ' rad.dev ') !== false && mcp_dev_user_allowed())
		echo "<label><input type='checkbox' name='mcp_dev' value='1'> <strong>Crear y modificar módulos</strong> (tablas nuevas, Generador y menú). "
			."Solo módulos generados y fuera de las carpetas del núcleo de RAD; cada cambio guarda la versión anterior.</label>";
	echo "<p><small>Puedes revocar el acceso cuando quieras en Mi Escritorio → Tokens MCP.</small></p>"
		."<button name='mcp_decision' value='allow'>Autorizar</button> "
		."<button name='mcp_decision' value='deny' class='secondary'>Cancelar</button></form></article>";
	mcp_page_close();
}
