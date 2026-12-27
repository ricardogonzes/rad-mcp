-- RAD MCP: instalación por SQL.
--
-- Importa este fichero en la base de datos de RAD (phpMyAdmin, Adminer, phpDBAdmin o
-- `mysql <bd> < install.sql`) después de copiar la carpeta mcp/ en modules/mcp/.
-- Crea las tablas mcp_* y las tres entradas de menú. Se puede importar varias veces:
-- no borra ni duplica nada. El secreto del ejecutor se genera solo en la primera llamada.
--
-- Si tu RAD usa otro nombre para la tabla de módulos (_DBT_MODULES), cambia `modulos` abajo.

SET NAMES utf8;

CREATE TABLE IF NOT EXISTS mcp_settings (
  k VARCHAR(64) NOT NULL PRIMARY KEY,
  v TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS mcp_tokens (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS mcp_clients (
  client_id VARCHAR(64) NOT NULL PRIMARY KEY,
  secret_hash CHAR(64) NULL,
  name VARCHAR(200) NOT NULL DEFAULT '',
  redirect_uris TEXT NOT NULL,
  auth_method VARCHAR(30) NOT NULL DEFAULT 'none',
  created_at DATETIME NOT NULL,
  created_ip VARCHAR(64) NOT NULL DEFAULT '',
  last_used_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS mcp_oauth_req (
  id CHAR(43) NOT NULL PRIMARY KEY,
  client_id VARCHAR(64) NOT NULL,
  params TEXT NOT NULL,
  csrf CHAR(43) NOT NULL,
  expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS mcp_codes (
  code_hash CHAR(64) NOT NULL PRIMARY KEY,
  client_id VARCHAR(64) NOT NULL,
  idusuario INT NOT NULL,
  usuario VARCHAR(255) NOT NULL,
  redirect_uri TEXT NOT NULL,
  code_challenge VARCHAR(128) NOT NULL,
  scope VARCHAR(100) NOT NULL,
  resource VARCHAR(255) NOT NULL DEFAULT '',
  expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS mcp_devhistory (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ts DATETIME NOT NULL,
  usuario VARCHAR(255) NOT NULL,
  directorio VARCHAR(64) NOT NULL,
  fichero VARCHAR(64) NOT NULL,
  motivo VARCHAR(255) NOT NULL DEFAULT '',
  prj MEDIUMBLOB NULL,
  php MEDIUMBLOB NULL,
  KEY k_mod (directorio, fichero, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS mcp_audit (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS mcp_rate (
  bucket VARCHAR(160) NOT NULL PRIMARY KEY,
  window_end DATETIME NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  KEY k_end (window_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS mcp_nonce (
  nonce CHAR(32) NOT NULL PRIMARY KEY,
  expires_at DATETIME NOT NULL,
  KEY k_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;


-- Entradas de menú (mismo grupo y perfiles que "Mi Escritorio → Datos Usuario" y "Administración → Usuarios").

-- Mi Escritorio → Tokens MCP
INSERT INTO modulos (directorio, fichero, grupomenu, literalmenu, activo, visible, perfiles, publico, orden, observaciones)
SELECT 'mcp', 'mistokens',
  COALESCE((SELECT m.grupomenu FROM modulos m WHERE m.directorio='coremods' AND m.fichero='usercontrol' AND m.grupomenu<>'' ORDER BY m.visible DESC LIMIT 1), 'Mi Escritorio'),
  'Tokens MCP', '1', '1',
  COALESCE((SELECT m.perfiles FROM modulos m WHERE m.directorio='coremods' AND m.fichero='usercontrol' AND m.grupomenu<>'' ORDER BY m.visible DESC LIMIT 1), NULL),
  IF(COALESCE((SELECT m.perfiles FROM modulos m WHERE m.directorio='coremods' AND m.fichero='usercontrol' AND m.grupomenu<>'' ORDER BY m.visible DESC LIMIT 1), '')<>'', '0', NULL),
  '50', 'Conector MCP: tokens personales y conexiones OAuth del usuario'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM modulos x WHERE x.directorio='mcp' AND x.fichero='mistokens');

-- Consentimiento OAuth: oculto y sin perfiles (se abre antes de iniciar sesión; la página manda al login).
INSERT INTO modulos (directorio, fichero, grupomenu, literalmenu, activo, visible, perfiles, publico, orden, observaciones)
SELECT 'mcp', 'authorize', NULL, NULL, '1', '0', NULL, NULL, '0', 'Conector MCP: consentimiento OAuth (oculto)'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM modulos x WHERE x.directorio='mcp' AND x.fichero='authorize');

-- Administración → MCP
INSERT INTO modulos (directorio, fichero, grupomenu, literalmenu, activo, visible, perfiles, publico, orden, observaciones)
SELECT 'mcp', 'admin',
  COALESCE((SELECT m.grupomenu FROM modulos m WHERE m.directorio='admin' AND m.fichero='usuarios' AND m.grupomenu<>'' ORDER BY m.visible DESC LIMIT 1), 'Administracion'),
  'MCP', '1', '1',
  COALESCE(NULLIF((SELECT m.perfiles FROM modulos m WHERE m.directorio='admin' AND m.fichero='usuarios' AND m.grupomenu<>'' ORDER BY m.visible DESC LIMIT 1), ''), ',sys,'),
  '0', '20', 'Conector MCP: tokens, clientes OAuth y auditoria'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM modulos x WHERE x.directorio='mcp' AND x.fichero='admin');

REPLACE INTO mcp_settings (k, v) VALUES ('installed_version', '1.2.2');
INSERT IGNORE INTO mcp_settings (k, v) VALUES ('installed_at', CONCAT(NOW(), ' por install.sql'));
