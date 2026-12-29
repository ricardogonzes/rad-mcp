# RAD MCP

Módulo para RAD (EDISA) que deja a Claude (claude.ai, Claude Desktop o Claude Code) trabajar en RAD **como el usuario que lo
autoriza**: con sus perfiles y permisos, y siempre a través del motor de RAD (validaciones, hooks, log). No modifica ningún
fichero de RAD.

Requisitos: RAD 2.x (PHP 7.0–7.4) o RAD 3.x (PHP 8.x), con mysqli. No necesita Composer, Node ni servicios aparte.

## Instalación

1. Copia la carpeta `mcp/` en `modules/` de RAD (debe quedar `modules/mcp/mcp.php`).
2. Importa `install.sql` en la base de datos de RAD.

Crea las tablas `mcp_*` y las entradas de menú *Tokens MCP* (Mi Escritorio) y *MCP* (Administración). Se puede importar
varias veces sin duplicar nada. Para comprobar la instalación, abre como admin `index.php?V_dir=mcp&V_mod=install`.

- **Actualizar:** sustituye los ficheros (conserva tu `config.mcp.local.php`) y vuelve a importar `install.sql`.
  Si PHP usa opcache con `revalidate_freq`, espera unos segundos antes de probar: puede seguir sirviendo la versión anterior.
- **Desinstalar:** importa `uninstall.sql` y borra la carpeta.

## Conectar Claude

URL del conector: `https://<tu-rad>/modules/mcp/mcp.php`

- **claude.ai / Claude Desktop:** Ajustes → Conectores → *Añadir conector personalizado*. Inicias sesión en RAD y autorizas.
- **Claude Code:** `claude mcp add --transport http rad https://<tu-rad>/modules/mcp/mcp.php` y después `/mcp`.
  También puedes crear un token personal en *Tokens MCP* y añadir `--header "Authorization: Bearer <token>"`.

Cada usuario gestiona y revoca sus tokens en *Tokens MCP*. El admin ve todos los tokens y la auditoría en *Administración → MCP*.

## Herramientas

- **Consulta:** `whoami`, `list_modules`, `describe_module`, `list_values`, `search` (filtros, orden y paginación),
  `get_record`, `export` (CSV) y `view_module`.
- **Ficheros adjuntos:** `get_file` lee los ficheros de los campos de tipo fichero o imagen de un registro, con los mismos
  permisos que ver la ficha:
  - las imágenes llegan a Claude como imagen (reducidas si son grandes);
  - Word, Excel, PowerPoint, OpenDocument, CSV y texto llegan como texto;
  - los PDF llegan como texto y, si están escaneados o se piden páginas concretas, como imágenes de las páginas.
    Para los PDF el servidor necesita `poppler-utils` (`apt install poppler-utils`).

  `put_file` sube un fichero a esos campos y `remove_file` lo quita, con los mismos permisos que modificar el registro en la
  web (permiso de escritura `rad.write`). El fichero se guarda como lo haría RAD (`files/<bd>/AAAA-M/…`, extensiones
  peligrosas con `.txt`) y el registro se actualiza con el UPDATE de RAD (hooks y log). El contenido puede ser texto que
  escribe Claude, base64 (hasta 10 MB) o una URL `https://` pública, que descarga el servidor (nunca de la red interna).

  Solo se leen ficheros que estén guardados en el registro y dentro de `files/` de RAD. Subir ficheros sigue siendo cosa de la web.
- **Escritura** (si el token lo permite): `create_record`, `update_record`, `delete_record`, con los hooks y validaciones
  del módulo.
- **Generador** (`dev_*`): crear tablas, generar y modificar módulos con phpGenRAD, editar el menú y volver a versiones
  anteriores. Funciona con el generador de RAD 2 (`.php` + `.prj.php`) y con el de RAD 3 (solo `.php`); lo elige solo.

El generador está activado por defecto. Para usarlo hacen falta tres cosas:
- que RAD deje al usuario abrir phpGenRAD;
- que el usuario marque *Crear y modificar módulos* al autorizar;
- que no se haya puesto `dev_enabled => false`.

No toca módulos del núcleo ni tablas de sistema, no admite código (PHP, JS, SQL libre) y guarda una copia antes de cada cambio.
Si un módulo no carga tras el cambio, vuelve solo a la versión anterior.

## Seguridad

- **Mismos permisos que en la web.** La sesión se reconstruye en cada llamada como en el login de RAD (perfiles, bloqueo,
  caducidad, IP permitidas), así que un cambio de permisos se aplica al momento.
- **Sin suplantación.** El usuario sale siempre del token y el cliente no puede pasar variables globales a RAD.
- **Vetados aunque seas admin:** terminal y editor de ficheros (`utilsdev`), `phpDBAdmin`, phpGenRAD directo, `coremods`
  y el propio `mcp`. Tampoco salen las claves, los tokens ni los campos de permisos (perfiles, admin, activo…).
- **Límites y auditoría:**
  - llamadas y escrituras por minuto y por usuario;
  - cada llamada queda en `mcp_audit`;
  - los errores no devuelven trazas, SQL ni rutas.
- **Ejecutor interno** (`worker.php`): solo atiende peticiones desde 127.0.0.1 y firmadas con HMAC.

## Configuración

Crea `config.mcp.local.php` con solo lo que quieras cambiar. Todas las opciones están comentadas en `config.mcp.php`.

```php
<?php return array(
    'token_max_days'   => 30,
    'allowed_profiles' => array('sys', 'edt'),   // vacío = todos; los admin siempre
    'dev_enabled'      => false,                 // desactiva el generador
    'files'            => array('upload' => false),  // solo lectura de ficheros ('enabled' => false: ni eso)
);
```

Otras opciones:
- `public_url`: ponla si `_DEF_URL` no es la URL externa.
- `worker_url`: ponla si el instalador dice que el ejecutor interno no responde (por ejemplo, porque Apache escucha en otro
  puerto).

## Pruebas

`tests/radmcp_test.py` es una batería de unas 365 comprobaciones (instalación por web y por SQL, usuarios y permisos,
tokens, protocolo, inyecciones, generador, ficheros adjuntos, OAuth, límites, auditoría, desinstalación). `tests/upgrade_test.py` prueba la
actualización desde la versión anterior. **Ejecútalas solo contra una instalación de RAD de pruebas**: crean y borran
usuarios, tablas y módulos. `tests/e2e_public.py` prueba una instalación por su URL pública (proxy, TLS); sin `--write`
solo lee, y sirve también para producción. Las instrucciones están al principio de cada script.

## Cambios

- **1.3.1**
  - Generador: admite los widgets de búsqueda con botón o caja de RAD (`bpopupdb`, `fpopupdb`, `fbpopupdb`), con su `list`.
  - Generador: los módulos antiguos con campos `TYPE=function` y un widget de búsqueda ya no se rechazan (solo los campos
    con `DTYPE=function` llevan un fichero `.php` en `EXTRA`).
- **1.3.0**
  - Nueva herramienta `get_file`: Claude puede leer los ficheros adjuntos de los registros (imágenes, PDF, Office, texto).
    `get_record` lista los ficheros de cada campo en `<campo>__files`.
  - Nuevas herramientas `put_file` y `remove_file` para subir y quitar ficheros adjuntos.
  - Arreglado: `update_record` vaciaba los campos de fichero del registro al cambiar otro campo.
- **1.2.2**
  - Doble factor (2FA) de RAD 3: los códigos (`usuarios.mailcode`, `usuarios.secretcode`) no se leen nunca, y activar o
    quitar el 2FA (`usuarios.dobleaut`) o cambiar el correo al que llega el código (`usuarios.email`) solo se hace por la web.
- **1.2.1**
  - Generador: una columna añadida sin solapa va a la primera solapa (antes heredaba la última, p. ej. "Notas").
  - Las páginas que solo usan el motor CRUD en algún caso (como `contents/articulos`) se tratan como páginas.
  - La respuesta 429 (límite de llamadas) devuelve el `id` de la petición.
- **1.2.0**
  - Seguridad: el generador rechaza títulos de campo que empiezan por `_` (phpGenRAD los escribe sin comillas, como código PHP).
    **Actualiza si usas el generador por MCP.**
  - Compatible con RAD 3.x (PHP 8): módulos con `RAD_modulo.php`/`RAD_campo` y generador nuevo sin `.prj.php`.
  - Al crear un grupo de menú nuevo, crea también su fila de grupo (si no, el módulo no salía en el menú) y activa el bloque izquierdo.
  - Los módulos con solapas tienen siempre una primera solapa, para que la web muestre todos los campos.
  - Arreglado: se perdían filtros con `<>` al leer un módulo existente.
  - El instalador acepta PHP 8 y genera el secreto del ejecutor si falta.
- **1.1.0** Primera versión publicada.

## Licencia

[MIT](LICENSE). Proyecto independiente, no afiliado a EDISA. No incluye código de RAD.
