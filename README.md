# RAD MCP: conector MCP para RAD

Un módulo RAD normal que deja a Claude (claude.ai, Claude Desktop o Claude Code) trabajar en RAD **como el usuario que lo
autoriza**: con su sesión, sus perfiles y sus permisos, y siempre a través del motor de RAD (`RAD_sql.php`,
`RAD_insert/update/delete.php`, hooks `pre*/post*`, `defaults`, `converttosql`, `RAD_printLog`). No ejecuta SQL que se salte esa
lógica y no modifica ningún fichero de RAD.

- PHP 7.0–7.4 (como RAD), mysqli. No necesita Composer, Node ni servicios aparte.
- MCP remoto por **Streamable HTTP** (JSON, sin SSE), versiones de protocolo 2024-11-05 a 2025-11-25.
- Autenticación con **OAuth 2.1** (registro dinámico, PKCE S256) o con **tokens personales**. Los tokens se guardan como
  hash SHA-256, caducan y se pueden revocar.
- Opcional: **generador por MCP** para crear tablas y módulos con phpGenRAD, siempre que el usuario lo permita.
- Instalación en dos pasos: copiar `mcp/` e importar `install.sql`.

## Instalación (dos pasos)

1. Copia la carpeta `mcp/` de este repositorio en `modules/` de RAD (debe quedar `modules/mcp/mcp.php`). Basta con que Apache
   la pueda leer. La carpeta se tiene que llamar `mcp`.
2. Importa **`install.sql`** en la base de datos de RAD (phpMyAdmin, Adminer, el phpDBAdmin de RAD o
   `mysql <bd> < install.sql`).

Ya está. `install.sql` crea las tablas `mcp_*` (InnoDB) y da de alta en `modulos`:
- **Tokens MCP** (`mcp/mistokens`), en el grupo y con los perfiles de "Datos Usuario" (*Mi Escritorio*);
- **MCP** (`mcp/admin`), en el grupo de Usuarios (*Administración*) y con los perfiles de ese módulo;
- `mcp/authorize`, oculto (pantalla de consentimiento OAuth).

Se puede importar más de una vez: no borra ni duplica nada. El secreto interno (HMAC) del ejecutor se genera solo, con
`random_bytes`, en la primera llamada; el SQL no lleva ningún secreto. Los usuarios que ya tenían sesión abierta ven las entradas
nuevas del menú al volver a entrar (RAD calcula los módulos permitidos en el login).

**Comprobar:** como administrador, abre `index.php?V_dir=mcp&V_mod=install`. La comprobación importante es *Ejecutor interno*:
`mcp.php` llama a `worker.php` por `127.0.0.1`, con el mismo esquema y puerto por los que llegó la petición y la ruta de RAD.
Si la web no se alcanza así desde el propio servidor (otro puerto interno, un proxy delante en la misma máquina...), pon
`worker_url` (ver Configuración). Esa página también tiene un botón *Instalar* que hace lo mismo que `install.sql`, por si prefieres
no importar SQL.

**Actualizar:** sustituye los ficheros (conserva `config.mcp.local.php`) y vuelve a importar `install.sql` (o pulsa *Actualizar
instalación*). **Desinstalar:** importa `uninstall.sql` (o escribe `DESINSTALAR` en la página de instalación) y borra la carpeta.
Se borran las tablas `mcp_*`, lo que anula todos los tokens, y las filas de `modulos` con `directorio='mcp'`.

## Conectar Claude

URL del conector: `https://<tu-rad>/modules/mcp/mcp.php` (la muestra el instalador y la página *Tokens MCP*).

- **claude.ai / Claude Desktop:** Ajustes → Conectores → *Añadir conector personalizado* → pega la URL. Claude abre RAD, inicias
  sesión con tu usuario y autorizas (lectura; lectura y escritura; y, si está activado, crear y modificar módulos).
  Si activas el generador después de conectar, desconecta y vuelve a conectar el conector para ver la casilla nueva.
- **Claude Code con OAuth:** `claude mcp add --transport http rad https://<tu-rad>/modules/mcp/mcp.php` y luego `/mcp` para autorizar.
- **Claude Code con token personal:** en RAD, *Mi Escritorio → Tokens MCP → Nuevo token*. El token solo se muestra una vez:
  ```
  claude mcp add --transport http rad https://<tu-rad>/modules/mcp/mcp.php --header "Authorization: Bearer radmcp_pat_…"
  ```

Cada usuario ve y revoca sus tokens y conexiones OAuth en *Tokens MCP*. Un administrador ve todos en *Administración → MCP*,
puede revocar uno o todos los de un usuario, borrar clientes OAuth y consultar la auditoría.

## Qué puede hacer Claude

| Herramienta | Qué hace |
|---|---|
| `whoami` | Usuario, perfiles, permisos del token. |
| `list_modules` | Módulos del menú que el usuario puede abrir (mismo cálculo que el menú de RAD). |
| `describe_module` | Campos visibles, tipos, listas de valores, claves, sub-listados y acciones permitidas. |
| `list_values` | Valores admitidos de un campo de lista (fija o de base de datos). |
| `search` | Listado con filtros (`=`, `!=`, `<`, `>`, `<=`, `>=`, `LIKE` (contiene), `NOT LIKE`, `BEGIN` (empieza por), `BETWEEN` (con `value_to`), `IS NULL`, `IS NOT NULL`), orden y paginación, a través de `RAD_sql.php`. |
| `get_record` | Ficha de un registro con sus sub-listados. |
| `create_record`, `update_record`, `delete_record` | Altas, cambios y bajas con todos los hooks y validaciones del módulo. Requieren permiso de escritura. |
| `export` | CSV (hasta `export_max_rows` filas). |
| `view_module` | Texto de un módulo manual (informes, cuadros de mando). |

Recursos: `rad://modules` y `rad://module/{idmod}`.

## Crear y modificar módulos (generador por MCP)

Activado por defecto. Con él, Claude crea tablas y genera o cambia módulos CRUD **con phpGenRAD**, igual que harías en la
web: los ficheros `.php` y `.prj.php` salen del propio generador, y la entrada de menú se da de alta con *Administración → Módulos*.
Hacen falta las tres cosas:

1. `'dev_enabled' => true`, que es el valor por defecto. Para quitarlo a todos, pon `'dev_enabled' => false` en `config.mcp.local.php`.
2. Que RAD deje al usuario abrir el Generador (`phpGenRAD/indexRAD`: admin, o un perfil de ese módulo).
3. Que el usuario marque *Crear y modificar módulos* al crear el token o al autorizar a Claude (permiso `rad.dev`). La casilla
   sale desmarcada y solo a quien cumple lo anterior.

| Herramienta | Qué hace |
|---|---|
| `dev_schema` | Tablas disponibles, perfiles, grupos del menú y módulos generados; con `table`, sus columnas y qué módulos la usan. |
| `dev_create_table`, `dev_add_columns` | Crear una tabla (InnoDB, con clave primaria) o añadir columnas. Tipos: int, bigint, smallint, tinyint, decimal, varchar, char, text, mediumtext, date, datetime, time. No borra ni cambia columnas. |
| `dev_get_module` | Definición de un módulo generado: opciones, campos, columnas de la tabla que faltan, entrada de menú y versiones guardadas. |
| `dev_generate_module` | Módulo nuevo sobre una tabla + entrada de menú (no pública; por defecto con los perfiles del usuario). Comprueba que carga; si no, lo deja inactivo. |
| `dev_update_module` | Cambiar opciones y campos, añadir columnas de la tabla o sub-listados. Guarda antes la versión actual y, si el resultado no carga, vuelve solo a la anterior. |
| `dev_update_menu` | Cualquier entrada de *Administración → Módulos* (también grupos y módulos del núcleo): grupo, texto, perfiles, activo, visible, público, portada, bloques, orden, enlace, URL amigable, icono, parámetros y META. |
| `dev_restore_module` | Volver a una versión guardada (`mcp_devhistory`, se guardan `dev_history_keep`). |

Límites, aunque el usuario sea admin:
- **Solo módulos generados y fuera del núcleo.** No toca las carpetas de `dev_denied_dirs` (admin, coremods, phpRAD, phpGenRAD,
  utilsdev, mcp…) ni módulos sin `.prj.php`. No genera módulos sobre `dev_denied_tables` (usuarios, perfiles, modulos, mcp_*…)
  ni añade columnas a `dev_noalter_tables`. Los sub-listados solo pueden ser de otros módulos generados.
- **Nada de código.** phpGenRAD escribe los valores del formulario dentro de cadenas PHP sin escaparlos y RAD evalúa como PHP un
  valor por defecto que empieza por `` ` `` (y como SQL uno que empieza por `'`). Por eso los textos no admiten `"`, `$`, `\`,
  `` ` ``, `<` ni `>`; no hay campos función propios, JavaScript (`onchange`…), hooks ni `parametros`; los filtros SQL pasan por
  una gramática mínima (columnas de la tabla, literales, comparadores, AND/OR/LIKE/IN/BETWEEN/IS NULL; sin funciones, `;` ni
  comentarios) y las listas se piden de forma estructurada (`options` o `list`).
- **Entradas de menú:** sin límites propios del MCP; manda RAD. Ojo: `parameters` con varias líneas se ejecuta como PHP (`eval`)
  en `modules.php`, y `public` abre el módulo a anónimos si no tiene perfiles.
- Cuentan como escrituras para el límite por minuto y quedan en la auditoría y en el log SQL de RAD (las DDL incluidas).

## Seguridad

- **El mismo usuario, los mismos permisos.** En cada llamada se relee la fila de `usuarios` y se reconstruye la sesión igual que
  `login()` de `coremods/usercontrol.php` (`SESSION_profiles`, `SESSION_idmods`, `SESSION_admin`…). Un cambio de perfiles o un
  bloqueo se aplica en la siguiente llamada. Se comprueban `activo` (que es como RAD aplica el bloqueo por intentos fallidos),
  la fecha de caducidad del usuario, el cambio de clave obligatorio e `IPpermitidas`/`IPdenegadas`.
- **Permisos de RAD sin reimplementarlos.** El ejecutor carga el `modules.php` real (activo, `is_modulepermitted`/`verifyProfile`,
  `parametros`) y el fichero real del módulo (`$menunew/edit/delete`, `$RAD_prfno*`, campos ocultos y de solo lectura,
  `$defaultfilter`, hooks `common`). Una pequeña capa (`overlay/`, que se antepone en `include_path`) solo recoge los resultados
  de `RAD_sql`/`RAD_insert`/`RAD_update`/`RAD_delete` y evita que se pinte HTML.
- **Sin suplantación ni escalada.** El usuario sale siempre del token. El cliente no puede elegir usuario, módulo por ruta
  (`V_dir` se toma de la tabla `modulos`), ni pasar variables globales: el ejecutor arranca RAD con `$_GET`/`$_POST`/`$_COOKIE`
  vacíos y solo inyecta parámetros de control conocidos y valores de campos que existen en `$fields`. Así se neutralizan
  `dbhost`, `sessionType`, `SQL_DEBUG`, `PHPSESSID`, `orderby`, etc. (riesgos R3–R11 de RAD).
- **Valores filtrados** antes de llegar a RAD: sin `\` ni caracteres de control (el escape de `converttosql` no trata `\`),
  operadores en lista blanca, sin `IN`, orden solo por campos ordenables, claves numéricas solo con dígitos y valores de listas
  (fijas o de BD) solo si existen. `value_to` solo se acepta con `between` y nunca con `'`: `RAD_sql.php` mete ese valor en el
  SQL sin escapar (fallo del núcleo, ver Seguridad de RAD más abajo).
- **Módulos y campos vetados** aunque el usuario sea admin: `utilsdev/*` (terminal, ficheros), `phpDBAdmin`, `phpGenRAD`
  (generador: solo a través de las herramientas `dev_*`, ver arriba), `admin/bloques`, `coremods/*` y el propio `mcp/*`.
  `admin/modulos` sí está disponible (todas sus columnas, `parametros` incluido) para quien RAD deje abrirlo; para vetarlo, añádelo a `blocked_modules`. Campos: `clave`/`password`, los de tipo
  md5/crypt/base64, `estadisticas.sesion` (ids de sesión) y `*.token`, `*.secret`, `*.api_key`, `*.phpsessid`.
- **Campos de solo lectura por MCP** (`readonly_fields`), aunque el módulo deje editarlos: en `usuarios`, `admin`, `perfil`,
  `activo`, `usuario`, `IPpermitidas`, `IPdenegadas`, los contadores de fallos y `fechacambioclave`; y `usuariosperfiles`,
  `perfilesmodulos`, `usuariosmodulos` y `perfiles.perfil` enteros. Así un asistente no puede dar permisos ni desbloquear cuentas.
- **Módulos con credenciales:** si un módulo tiene una columna de clave que se pide al dar de alta (como Usuarios), las altas
  se hacen en la web. Al modificar un registro, el MCP reenvía el valor guardado de todas las columnas que no cambian, igual
  que el formulario web, así que la clave y los campos ocultos no se tocan.
- **Ejecutor interno protegido:** solo acepta 127.0.0.1/::1, firma HMAC-SHA256, marca de tiempo de ±60 s y nonce de un solo uso.
- **Límites:** llamadas por minuto y por hora por usuario, escrituras por minuto, fallos de token y peticiones OAuth por IP.
- **Auditoría:** cada llamada queda en `mcp_audit` (usuario, IP, herramienta, módulo, resultado, duración). Las escrituras, además,
  en el log SQL de RAD con el usuario real. Los errores devueltos no incluyen trazas, SQL ni rutas.

## Configuración

No edites `config.mcp.php`: crea `config.mcp.local.php` con solo lo que cambies:

```php
<?php return array(
    'token_max_days'   => 30,
    'allowed_profiles' => array('sys', 'edt'),   // vacío = todos; los admin siempre
    'check_ip'         => 'both',                // issue | call | both
    'client_ip_header' => 'CF-Connecting-IP',    // solo si REMOTE_ADDR está en trusted_proxies
    'trusted_proxies'  => array('10.0.0.5'),     // IP del proxy (cloudflared, nginx...)
    'worker_url'       => 'http://127.0.0.1:8080',   // solo si el ejecutor no se alcanza por 127.0.0.1 y el puerto de la web
    'blocked_modules'  => array('utilsdev/*', 'phpDBAdmin/*', 'phpGenRAD/*', 'phpRAD/*',
                                'admin/bloques', 'coremods/*', 'mcp/*', 'FACTURAS/*'),
);
```

Todas las claves están comentadas en `config.mcp.php`. `rate` se fusiona clave a clave; las demás listas se sustituyen enteras.

## Detrás de un proxy (Cloudflare Tunnel, etc.)

- La IP que ve RAD (y la que se compara con `IPpermitidas`) es `REMOTE_ADDR`. Si llega la del proxy, configura
  `client_ip_header` y `trusted_proxies`.
  Sin eso, todas las peticiones parecen venir de la misma IP: `IPpermitidas` se compara con la del proxy y el límite de
  fallos de token por IP se comparte. (El login web de RAD también acepta la cabecera `Client-IP`, que pone el propio
  cliente; el MCP no la usa nunca.) Ese límite solo frena
  tokens no válidos: un token válido sigue entrando aunque otro cliente detrás del mismo proxy lo haya agotado.
- Las URL públicas salen de `_DEF_URL`; si no es la URL externa, pon `public_url`.
- El descubrimiento OAuth usa `…/modules/mcp/oauth.php/.well-known/…` (PATH_INFO), así que no hace falta `mod_rewrite` ni `.htaccess`.

## Cosas de RAD que conviene saber

- **`$RAD_prfno*` vale para cualquier perfil del usuario.** Si un módulo tiene `RAD_prfnodelete=usr` y un administrador también
  tiene el perfil `usr`, tampoco puede borrar (en la web pasa lo mismo). El MCP no lo corrige: aplica las reglas de RAD.
- **Sesiones abiertas:** RAD calcula los módulos permitidos al iniciar sesión, pero el MCP los recalcula en cada llamada.
  Un cambio de perfiles se nota antes por MCP que en una sesión web ya abierta.
- **Seguridad de RAD:** `RAD_sql.php` concatena sin escapar el segundo valor de un filtro "entre" (`searchvalueTO`). El MCP lo
  neutraliza, pero la web de RAD sigue expuesta. Hay que corregirlo en el núcleo.
- **opcache:** RAD revalida los `.php` cada `opcache.revalidate_freq` segundos (2 por defecto). Si se reescribe un módulo y se
  vuelve a leer enseguida, PHP puede ejecutar la versión anterior. El generador por MCP invalida los ficheros que escribe.
- **Seguridad de RAD:** el login web da por buena `IPpermitidas` si coincide `REMOTE_ADDR` **o** la cabecera `Client-IP`,
  que controla el cliente, así que en la web esa restricción se puede saltar. El MCP solo usa la IP real (o la del proxy de confianza).

## Ficheros

```
install.sql          tablas mcp_* y entradas de menú (instalación por SQL)
uninstall.sql        desinstalación por SQL
mcp/                 el módulo: cópialo en modules/mcp/
  mcp.php            endpoint MCP (JSON-RPC)
  oauth.php          OAuth 2.1: metadatos, /register, /authorize, /token, /revoke
  worker.php         ejecutor interno (solo 127.0.0.1 + HMAC)
  install.php        diagnóstico e instalación por web (index.php?V_dir=mcp&V_mod=install)
  mistokens.php      tokens del usuario                (Mi Escritorio → Tokens MCP)
  admin.php          administración y auditoría        (Administración → MCP)
  authorize.php      consentimiento OAuth
  config.mcp.php     configuración por defecto (los cambios, en config.mcp.local.php)
  lib/               código común (dev.php, worker_dev.php y devcommon.php: generador por MCP)
  overlay/           capa que intercepta el motor CRUD de RAD sin modificarlo
```

## Licencia

[MIT](LICENSE). RAD es un framework de EDISA (EDISA Open Source); este módulo es un proyecto independiente, no está
afiliado a EDISA y no incluye código de RAD: se instala junto a él y usa su motor tal cual.
