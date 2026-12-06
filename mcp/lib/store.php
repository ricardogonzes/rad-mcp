<?php
/*
 * Acceso a las tablas propias del módulo (mcp_*) con sentencias preparadas
 * sobre la conexión mysqli de RAD. Estas escrituras no pasan por sql_query()
 * a propósito: son datos del MCP (tokens, auditoría), no datos de negocio,
 * y no deben ensuciar privado/<bd>.log.sql.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

function mcp_db() { return $GLOBALS['RAD_dbi']; }

/* Ejecuta una sentencia preparada. $types al estilo mysqli ('s','i','d'). */
function mcp_q($sql, $types = '', $params = array()) {
	$db = mcp_db();
	$st = $db->prepare($sql);
	if (!$st) { mcp_store_error($db->error); return false; }
	if ($types !== '') {
		$refs = array($types);
		foreach ($params as $i => $v) { $params[$i] = $v; $refs[] = &$params[$i]; }
		call_user_func_array(array($st, 'bind_param'), $refs);
	}
	if (!$st->execute()) { mcp_store_error($st->error); $st->close(); return false; }
	return $st;
}

function mcp_store_error($e) {
	error_log('RAD MCP store: '.$e);
}

function mcp_all($sql, $types = '', $params = array()) {
	$st = mcp_q($sql, $types, $params);
	if (!$st) return array();
	$res = $st->get_result();
	$rows = array();
	if ($res) while ($r = $res->fetch_assoc()) $rows[] = $r;
	$st->close();
	return $rows;
}

function mcp_one($sql, $types = '', $params = array()) {
	$r = mcp_all($sql, $types, $params);
	return $r ? $r[0] : null;
}

function mcp_exec($sql, $types = '', $params = array()) {
	$st = mcp_q($sql, $types, $params);
	if (!$st) return false;
	$n = $st->affected_rows;
	$id = $st->insert_id;
	$st->close();
	return array('affected' => $n, 'id' => $id);
}

function mcp_tables_installed() {
	$r = mcp_db()->query("SHOW TABLES LIKE 'mcp\\_settings'");
	return $r && $r->num_rows > 0;
}

function mcp_setting($k, $default = null) {
	if (!isset($GLOBALS['__mcp_settings'])) $GLOBALS['__mcp_settings'] = array();
	if (array_key_exists($k, $GLOBALS['__mcp_settings'])) return $GLOBALS['__mcp_settings'][$k];
	$r = mcp_one('SELECT v FROM mcp_settings WHERE k=?', 's', array($k));
	if (!$r) return $default;
	return $GLOBALS['__mcp_settings'][$k] = $r['v'];
}

function mcp_setting_set($k, $v) {
	unset($GLOBALS['__mcp_settings'][$k]);
	return mcp_exec('REPLACE INTO mcp_settings (k, v) VALUES (?, ?)', 'ss', array($k, $v));
}

/* Secreto del ejecutor. Si no existe (instalación con install.sql) se genera aquí la primera vez,
   con random_bytes; INSERT IGNORE + relectura: si dos peticiones llegan a la vez, gana una sola. */
function mcp_worker_secret() {
	$s = mcp_setting('worker_secret');
	if ($s) return $s;
	if (!mcp_tables_installed()) return null;
	mcp_exec('INSERT IGNORE INTO mcp_settings (k, v) VALUES (?, ?)', 'ss', array('worker_secret', bin2hex(random_bytes(32))));
	unset($GLOBALS['__mcp_settings']['worker_secret']);
	return mcp_setting('worker_secret');
}

/* ------------------------------------------------------------- esquema */

function mcp_schema_sql() {
	$t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8';
	return array(
		'mcp_settings' => "CREATE TABLE IF NOT EXISTS mcp_settings (
			k VARCHAR(64) NOT NULL PRIMARY KEY,
			v TEXT NOT NULL
		) $t",
		'mcp_tokens' => "CREATE TABLE IF NOT EXISTS mcp_tokens (
			id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
			kind VARCHAR(10) NOT NULL,
			idusuario INT NOT NULL,
			usuario VARCHAR(255) NOT NULL,
			name VARCHAR(120) NOT NULL DEFAULT '',
			client_id VARCHAR(64) NULL,
			scope VARCHAR(100) NOT NULL DEFAULT 'rad.read rad.write',
			token_hash CHAR(64) NOT NULL,
			token_hint VARCHAR(20) NOT NULL DEFAULT '',
			expires_at DATETIME NOT NULL,
			refresh_hash CHAR(64) NULL,
			refresh_prev_hash CHAR(64) NULL,
			refresh_expires_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			created_ip VARCHAR(64) NOT NULL DEFAULT '',
			last_used_at DATETIME NULL,
			last_ip VARCHAR(64) NULL,
			revoked_at DATETIME NULL,
			revoked_by VARCHAR(255) NULL,
			UNIQUE KEY uk_token (token_hash),
			KEY k_refresh (refresh_hash),
			KEY k_refresh_prev (refresh_prev_hash),
			KEY k_user (idusuario)
		) $t",
		'mcp_clients' => "CREATE TABLE IF NOT EXISTS mcp_clients (
			client_id VARCHAR(64) NOT NULL PRIMARY KEY,
			secret_hash CHAR(64) NULL,
			name VARCHAR(200) NOT NULL DEFAULT '',
			redirect_uris TEXT NOT NULL,
			auth_method VARCHAR(30) NOT NULL DEFAULT 'none',
			created_at DATETIME NOT NULL,
			created_ip VARCHAR(64) NOT NULL DEFAULT '',
			last_used_at DATETIME NULL
		) $t",
		'mcp_oauth_req' => "CREATE TABLE IF NOT EXISTS mcp_oauth_req (
			id CHAR(43) NOT NULL PRIMARY KEY,
			client_id VARCHAR(64) NOT NULL,
			params TEXT NOT NULL,
			csrf CHAR(43) NOT NULL,
			expires_at DATETIME NOT NULL
		) $t",
		'mcp_codes' => "CREATE TABLE IF NOT EXISTS mcp_codes (
			code_hash CHAR(64) NOT NULL PRIMARY KEY,
			client_id VARCHAR(64) NOT NULL,
			idusuario INT NOT NULL,
			usuario VARCHAR(255) NOT NULL,
			redirect_uri TEXT NOT NULL,
			code_challenge VARCHAR(128) NOT NULL,
			scope VARCHAR(100) NOT NULL,
			resource VARCHAR(255) NOT NULL DEFAULT '',
			expires_at DATETIME NOT NULL
		) $t",
		// Versiones de los módulos que cambia el generador por MCP (para deshacer).
		'mcp_devhistory' => "CREATE TABLE IF NOT EXISTS mcp_devhistory (
			id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
			ts DATETIME NOT NULL,
			usuario VARCHAR(255) NOT NULL,
			directorio VARCHAR(64) NOT NULL,
			fichero VARCHAR(64) NOT NULL,
			motivo VARCHAR(255) NOT NULL DEFAULT '',
			prj MEDIUMBLOB NULL,
			php MEDIUMBLOB NULL,
			KEY k_mod (directorio, fichero, id)
		) $t",
		'mcp_audit' => "CREATE TABLE IF NOT EXISTS mcp_audit (
			id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
			ts DATETIME NOT NULL,
			usuario VARCHAR(255) NOT NULL DEFAULT '',
			token_id INT NULL,
			ip VARCHAR(64) NOT NULL DEFAULT '',
			method VARCHAR(40) NOT NULL DEFAULT '',
			tool VARCHAR(40) NOT NULL DEFAULT '',
			idmod INT NULL,
			module VARCHAR(255) NOT NULL DEFAULT '',
			outcome VARCHAR(10) NOT NULL DEFAULT '',
			message VARCHAR(255) NOT NULL DEFAULT '',
			ms INT NOT NULL DEFAULT 0,
			KEY k_ts (ts),
			KEY k_user (usuario, ts)
		) $t",
		'mcp_rate' => "CREATE TABLE IF NOT EXISTS mcp_rate (
			bucket VARCHAR(160) NOT NULL PRIMARY KEY,
			window_end DATETIME NOT NULL,
			hits INT NOT NULL DEFAULT 0,
			KEY k_end (window_end)
		) $t",
		'mcp_nonce' => "CREATE TABLE IF NOT EXISTS mcp_nonce (
			nonce CHAR(32) NOT NULL PRIMARY KEY,
			expires_at DATETIME NOT NULL,
			KEY k_exp (expires_at)
		) $t",
	);
}

/* ---------------------------------------------------- límites de frecuencia */

/* Cuenta un acceso en la ventana; devuelve true si se ha superado el límite. */
function mcp_rate_hit($bucket, $limit, $window_seconds) {
	if ($limit <= 0) return false;
	$slot = (int)floor(time() / $window_seconds);
	$key = substr($bucket, 0, 120).':'.$slot;
	$end = mcp_dt(($slot + 1) * $window_seconds);
	mcp_exec('INSERT INTO mcp_rate (bucket, window_end, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits=hits+1',
		'ss', array($key, $end));
	$r = mcp_one('SELECT hits FROM mcp_rate WHERE bucket=?', 's', array($key));
	if (mt_rand(1, 200) === 1) mcp_exec('DELETE FROM mcp_rate WHERE window_end < ?', 's', array(mcp_now()));
	return $r && (int)$r['hits'] > $limit;
}

function mcp_rate_count($bucket, $window_seconds) {
	$slot = (int)floor(time() / $window_seconds);
	$r = mcp_one('SELECT hits FROM mcp_rate WHERE bucket=?', 's', array(substr($bucket, 0, 120).':'.$slot));
	return $r ? (int)$r['hits'] : 0;
}

/* ------------------------------------------------------------- auditoría */

function mcp_audit($a) {
	$d = array_merge(array('usuario' => '', 'token_id' => null, 'ip' => '', 'method' => '', 'tool' => '',
		'idmod' => null, 'module' => '', 'outcome' => '', 'message' => '', 'ms' => 0), $a);
	mcp_exec('INSERT INTO mcp_audit (ts, usuario, token_id, ip, method, tool, idmod, module, outcome, message, ms)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'ssisssisssi', array(
		mcp_now(), substr($d['usuario'], 0, 255), $d['token_id'], substr($d['ip'], 0, 64),
		substr($d['method'], 0, 40), substr($d['tool'], 0, 40), $d['idmod'], substr($d['module'], 0, 255),
		substr($d['outcome'], 0, 10), mb_substr(mcp_safe_msg($d['message'], 250), 0, 250, 'UTF-8'), (int)$d['ms']));
	if (mt_rand(1, 500) === 1) {
		$days = max(1, (int)mcp_cfg('audit_retention_days', 180));
		mcp_exec('DELETE FROM mcp_audit WHERE ts < ?', 's', array(mcp_dt(time() - $days * 86400)));
		mcp_exec('DELETE FROM mcp_nonce WHERE expires_at < ?', 's', array(mcp_now()));
		mcp_exec('DELETE FROM mcp_oauth_req WHERE expires_at < ?', 's', array(mcp_now()));
		mcp_exec('DELETE FROM mcp_codes WHERE expires_at < ?', 's', array(mcp_now()));
	}
}
