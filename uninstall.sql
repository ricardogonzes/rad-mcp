-- RAD MCP: desinstalación por SQL. Borra las entradas de menú y las tablas mcp_*
-- (tokens, clientes OAuth, auditoría e historial del generador). No toca los módulos
-- generados ni las tablas creadas con el generador. Después borra la carpeta modules/mcp/.

DELETE FROM modulos WHERE directorio='mcp';
DROP TABLE IF EXISTS mcp_settings, mcp_tokens, mcp_clients, mcp_oauth_req, mcp_codes, mcp_devhistory, mcp_audit, mcp_rate, mcp_nonce;
