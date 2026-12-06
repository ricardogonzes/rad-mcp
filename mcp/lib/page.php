<?php
/*
 * Utilidades para las pantallas del módulo que se abren dentro de RAD
 * (index.php?V_dir=mcp&V_mod=...): authorize, mistokens, admin e install.
 * Se ejecutan con la sesión web normal del usuario, a través de modules.php.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

function mcp_page_guard() {
	if (!function_exists('is_user') || !function_exists('getSessionVar') || !defined('_DEF_dbname') || empty($GLOBALS['RAD_dbi'])) {
		http_response_code(404); exit;
	}
	mysqli_report(MYSQLI_REPORT_OFF);
}

function mcp_h($s) { return htmlspecialchars(mcp_utf8((string)$s), ENT_QUOTES, 'UTF-8'); }

function mcp_csrf() {
	$t = getSessionVar('SESSION_mcp_csrf');
	if ($t === '' || strlen($t) < 30) { $t = mcp_random(24); setSessionVar('SESSION_mcp_csrf', $t, 0); }
	return $t;
}
function mcp_csrf_field() { return "<input type='hidden' name='mcp_csrf' value='".mcp_h(mcp_csrf())."'>"; }
function mcp_csrf_ok() {
	return isset($_POST['mcp_csrf']) && is_string($_POST['mcp_csrf']) && hash_equals(mcp_csrf(), $_POST['mcp_csrf']);
}

function mcp_current_user() {
	$u = base64_decode(getSessionVar('SESSION_user'));
	if ($u === '' || $u === false) return null;
	return mcp_user_row_by_name($u);
}

function mcp_page_open($title) {
	global $headeroff;
	include_once('header.php');
	if (function_exists('OpenTable')) OpenTable();
	echo "<div class='mcp-page'><h2>".mcp_h($title)."</h2>\n";
	echo "<style>.mcp-page table{width:100%;font-size:.9em}.mcp-page code{word-break:break-all}.mcp-ok{color:#2e7d32}.mcp-bad{color:#c62828}"
		.".mcp-token{font-family:monospace;padding:.6em;border:1px dashed #888;word-break:break-all;user-select:all}"
		.".mcp-page form.inline{display:inline;margin:0}.mcp-page form.inline button{padding:.2em .6em;margin:0;font-size:.85em;width:auto}</style>\n";
}

function mcp_page_close() {
	echo "</div>\n";
	if (function_exists('CloseTable')) CloseTable();
	include_once('footer.php');
}

function mcp_page_msg($msg, $ok = true) {
	echo "<p class='".($ok ? 'mcp-ok' : 'mcp-bad')."'><strong>".mcp_h($msg)."</strong></p>\n";
}

function mcp_redirect_clean($url) {
	while (ob_get_level() > 0) ob_end_clean();
	if (!headers_sent()) { header('Location: '.$url, true, 302); }
	else echo "<script>location.href=".json_encode($url).";</script><a href='".mcp_h($url)."'>Continuar</a>";
	exit;
}
