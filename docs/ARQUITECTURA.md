# Arquitectura de Inventario TI

Guía para entender el sistema, leer su código y operarlo. Para el uso diario está el [manual de operación](MANUAL_OPERACION.md); para los comandos básicos, el [README](../README.md).

## 1. Qué es

Controla los equipos de TI de la empresa durante toda su vida: entran por un **ingreso a bodega**, se entregan a una persona o se instalan en un área, pasan por mantenimiento, se cuentan en **tomas físicas** y salen con una **baja** aprobada. Cada cambio queda en un **kardex** que no se puede modificar. Cada mes, Contabilidad puede congelar un **cierre** con los valores.

Maneja tres clases de cosas:

| Clase | Se controla | Ejemplo |
|---|---|---|
| Activo | Una por una, con código y serie | Laptop, monitor, disco |
| Consumible | Por cantidad y costo promedio | Tóner, cables |
| Licencia | Por cupos y claves cifradas | Office, antivirus |

## 2. Reglas que explican casi todo

1. **Nada entra sin validar.** Compras registra lo que llegó y TI lo cuenta y confirma. Hay dos excepciones, ambas del administrador de TI: *Nuevo activo* (equipos sin factura) e *Importar Excel* (solo hasta el primer cierre mensual).
2. **Nadie aprueba lo que pidió.** Bajas, ajustes de stock, diferencias de un ingreso y reclasificaciones se piden y otra persona las aprueba. Por eso hacen falta dos administradores de TI.
3. **Cada rol ve solo lo que trabaja.** Lo que no puede hacer no se le muestra, y el servidor responde 403 de todas formas.
4. **La seguridad está en dos capas.** La aplicación filtra por sede y Oracle vuelve a filtrar con VPD, aunque la consulta tenga un error.
5. **El historial no se reescribe.** El kardex, la auditoría y el cierre mensual solo aceptan inserciones.
6. **Nada se borra.** «Eliminar» archiva el registro con su historial (borrado lógico); la base rechaza el borrado físico.
7. **Cada escritura se aplica una sola vez.** Dos personas a la vez, un doble clic o un reintento tras un corte no duplican ni pisan nada (ver [Concurrencia](#concurrencia-e-idempotencia)).

## 3. Piezas y cómo se conectan

```mermaid
flowchart LR
    U[Navegador] -- HTTPS 443 --> C[Caddy]
    C -- "/api, /health" --> A[API PHP<br>FrankenPHP + Symfony]
    C -- "todo lo demás" --> N[Nginx<br>React compilado]
    A --> O[(Oracle 21c)]
    A --> R[(Redis)]
    A --> M[(MinIO)]
    W[Worker PHP] --> O
    W --> R
    W --> SMTP[Correo]
    W --> AD[Active Directory]
    MI[Migrador] --> O
    BD[backup_db] --> O
    BM[backup_minio] --> M
    BD --> B[/Carpeta de respaldos/]
    BM --> B
    B --> RE[backup_replica]
```

| Servicio | Qué hace | Si se cae | Memoria máx. |
|---|---|---|---|
| `caddy` | Única puerta de entrada: HTTPS, cabeceras de seguridad y reparto de peticiones | Nadie entra | 256 MB |
| `frontend` | Nginx sirve los archivos de React | No carga la página; la API sigue viva | 256 MB |
| `api_php` | Toda la lógica de negocio | La página abre, pero no funciona | 1 GB |
| `worker_php` | Tareas de fondo: correos, purgas, alertas, AD | Se acumulan los correos; no se pierden | 512 MB |
| `oracle` | Todos los datos | Sistema detenido | 3 GB |
| `redis` | Memoria temporal: límites de peticiones, caché de sesión y cerrojos | Funciona más lento y con límites locales; no guarda datos de negocio | 256 MB |
| `minio` | Archivos adjuntos (facturas, fotos, actas) | No se suben ni se abren adjuntos | Sin límite |
| `minio_init` | Una vez al arrancar: crea el bucket, el versionado, el cifrado y el usuario | Bloquea el arranque de la API | — |
| `migrador` | Una vez al desplegar: migra la base e instala la seguridad | Aborta el despliegue a propósito | 512 MB |
| `backup_db` | Respaldo de Oracle cada hora | Se activa una alerta | 512 MB |
| `backup_minio` | Copia cada adjunto al subirse | Se reintenta con una copia completa | 256 MB |
| `backup_replica` | Copia los respaldos a otro disco o a un destino de red, y prueba el destino que se define en pantalla | Sin copia externa; se activa una alerta | 256 MB |

**Redes de Docker:**
- `internal`, sin salida a Internet: Oracle, Redis, MinIO, migrador y respaldos.
- `salida`: Caddy y Nginx.
- La API y el worker están en las dos: necesitan los datos y también SMTP, AD y SSO.
- Solo Caddy publica puertos (80 y 443).

**Dos usuarios de Oracle:**
- `INVENTARIO` es el dueño del esquema; lo usan el migrador y los respaldos.
- `INVENTARIO_APP` lo usan la API y el worker. Solo lee y escribe filas: no puede cambiar tablas, políticas VPD ni disparadores.

## 4. Integraciones: qué hacen y cómo se gestionan

Los comandos de esta sección se ejecutan desde `backend/` en Git Bash. Antes, en Git Bash, conviene `export MSYS_NO_PATHCONV=1`.

Después de cambiar un valor de `deploy/.env`, aplique con `bash herramientas/desplegar.sh`: reinicia lo necesario y antes hace un respaldo verificado.

### Caddy (la puerta de entrada)

**Archivo:** `backend/deploy/Caddyfile`.

**Qué hace:**
- Obtiene y renueva el certificado HTTPS. Con `TLS_EMISOR=internal` (por defecto) lo emite su CA privada; con un correo en `TLS_EMISOR` y un dominio público, Let's Encrypt.
- Agrega cabeceras de seguridad como HSTS y `X-Frame-Options`.
- Reparte: `/api/*` y `/health` van a la API, y lo demás a Nginx.
- Bloquea desde afuera `/metrics` y `/health/full` con un 403.
- Pasa la IP real del cliente en `X-Real-IP` y `X-Forwarded-For`; de ella dependen los límites de peticiones, las sesiones y la auditoría. Es la IP de la conexión, salvo que llegue de un proxy de confianza (`EDGE_TRUSTED_PROXIES`, por defecto solo `127.0.0.1/32`): entonces se toma la de `X-Forwarded-For`. Una cabecera enviada por cualquier otro equipo se ignora, así que nadie puede hacerse pasar por otra IP.
- **Docker Desktop no deja ver la IP real**: su reenvío de puertos hace que todos los usuarios lleguen con la dirección de su red interna (por ejemplo `172.19.0.1`). Ninguna configuración de la aplicación lo corrige. Con Docker Engine en Linux (servidor Linux, o WSL 2 con red reflejada) se ve la IP de cada equipo. El panel *Configuración › Alta disponibilidad* del SUPER_ADMIN avisa cuando el motor la oculta ([instalación](INSTALACION_CLIENTE.md#ip-real-de-los-usuarios)).

| Tarea | Cómo |
|---|---|
| Cambiar la dirección del sitio | `DOMAIN`, `BACKEND_CORS_ORIGINS`, `FRONTEND_BASE_URL` y `TLS_DEFAULT_SNI` en `deploy/.env` ([puesta en marcha](PUESTA_EN_MARCHA.md#4-configuración)); con Let's Encrypt, además los puertos 80 y 443 abiertos a Internet |
| Aplicar un cambio del Caddyfile | `bash herramientas/desplegar.sh recargar` (sin cortar conexiones) |
| Ver el acceso y los errores | `docker logs inventario-caddy-1 --tail 100` |
| Entrar por IP | `TLS_DEFAULT_SNI=<ip>`: quien entra por IP no envía nombre y Caddy necesita saber qué certificado usar |
| Usar la CA privada (red interna) | Con un nombre interno o una IP, Caddy emite el certificado con su propia CA («Caddy Local Authority», raíz válida 10 años) y lo renueva solo. Exporte la raíz con `docker exec inventario-caddy-1 cat /data/caddy/pki/authorities/local/root.crt > caddy-root.crt` e instálela en los equipos como entidad raíz de confianza (por GPO); así el navegador deja de avisar |

Los certificados viven en el volumen `inventario_caddy_data`. No lo borre: con Let's Encrypt, repetir la emisión puede toparse con su límite.

### Nginx (la interfaz)

**Archivos:** `frontend/nginx.conf` y `frontend/Dockerfile`.

**Qué hace:** solo sirve los archivos compilados de React. No conoce la API.
- Los archivos con hash (`*.js`, `*.css`) se guardan un año en el navegador: cada versión tiene otro nombre.
- `index.html` nunca se guarda, para que siempre cargue la última versión.
- Cualquier ruta desconocida devuelve `index.html`, y React decide qué mostrar.
- Aplica la política de contenido (CSP) que limita de dónde pueden venir los scripts.

**¿Por qué Caddy y Nginx?** Caddy resuelve HTTPS y el reparto; Nginx viene empaquetado dentro de la imagen de la interfaz. Un cambio en `nginx.conf` requiere reconstruir la imagen: `bash herramientas/desplegar.sh`.

**Regla de Nginx que conviene conocer:** si un bloque `location` tiene su propio `add_header`, deja de heredar los del servidor. Por eso las cabeceras se repiten en cada bloque.

### FrankenPHP y Symfony (la API)

**Archivos:** `backend/docker/Dockerfile`, `backend/docker/Caddyfile` (el interno, no el del borde), `backend/docker/php.ini`.

FrankenPHP es un servidor de PHP en **modo worker**: mantiene Symfony cargado en memoria entre peticiones, y por eso responde rápido. Tiene una consecuencia para quien programa: **una variable o servicio con estado sobrevive a la petición**. Por ejemplo, el contexto VPD se limpia al terminar cada petición y otra vez al empezar la siguiente (`Db/ContextoRls.php`).

| Tarea | Cómo |
|---|---|
| Cambiar el número de hilos | `FRANKENPHP_WORKERS` en `deploy/.env.php` |
| Ver los logs (JSON, con `request_id`) | `docker logs inventario-api_php-1 --tail 100` |
| Comprobar el estado | `bash herramientas/desplegar.sh estado` |
| Listar todas las rutas | `docker exec inventario-api_php-1 php bin/console debug:router` |

### Oracle 21c XE (los datos)

**Archivos:** `backend/api/migrations/` (estructura), `backend/api/src/Esquema/` (seguridad), `backend/deploy/oracle/`.

XE es gratuito y tiene límites: 12 GB de datos de usuario, 2 CPU y 2 GB de memoria para la base. No incluye Data Guard: la protección viene de los respaldos horarios y la réplica.

`oracle/vigilante.sh` es el proceso principal del contenedor: si la instancia muere, hace salir al contenedor para que Docker lo reinicie.

| Tarea | Cómo |
|---|---|
| Consultar (hágalo solo con `SELECT`) | `docker exec inventario-api_php-1 php bin/console dbal:run-sql 'SELECT COUNT(*) FROM "INV_ACTIVO"'` |
| Verificar migraciones y VPD sin cambiar nada | `bash herramientas/desplegar.sh esquema` |
| Respaldar ahora | `bash herramientas/desplegar.sh respaldar` |
| Ver si el kardex está íntegro | Menú *Trazabilidad*, o `GET /api/v1/inventario/kardex/verificar` |

Los nombres de tabla y columna antiguos llevan comillas y distinguen mayúsculas (`"INV_ACTIVO"."ACT_Codigo_Interno"`); los módulos nuevos no (`PUR_GOODS_RECEIPT.GRC_CODE`).

### Redis (memoria temporal)

**Archivo:** configurado en `backend/deploy/docker-compose.yml`.

Guarda tres cosas: contadores de límites de peticiones, una caché corta de autenticación y cerrojos para que una tarea no corra dos veces. **No persiste nada** (`--save ""`, `appendonly no`) y al llenarse descarta lo más viejo. Se puede reiniciar sin perder datos de negocio.

```bash
docker exec inventario-redis-1 sh -c 'redis-cli -a "$REDIS_PASSWORD" --no-auth-warning info memory | grep used_memory_human'
docker exec inventario-redis-1 sh -c 'redis-cli -a "$REDIS_PASSWORD" --no-auth-warning dbsize'
```

### MinIO (archivos)

**Archivos:** el servicio y `minio_init` en `docker-compose.yml`; el código en `backend/api/src/Adjuntos/`.

Es un almacén compatible con Amazon S3 que corre en el mismo equipo. La base guarda solo los datos del adjunto (`INV_ADJUNTO`), y el archivo va a MinIO. El navegador nunca habla con MinIO: la API revisa los permisos y entrega el archivo.

Lo que queda configurado:
- **Bucket privado:** `lombardi-adjuntos`.
- **Versionado:** un archivo borrado se puede recuperar durante 90 días (`MINIO_VERSIONS_RETENTION_DAYS`).
- **Cifrado en reposo:** con `MINIO_KMS_SECRET_KEY`. **Si se pierde esa clave, no se pueden leer los archivos.** Guárdela aparte de los respaldos.
- **Usuario de la API:** `MINIO_APP_USER`, limitado a ese bucket.

La consola web (puerto 9001) no está publicada a propósito. Se administra con `mc`, desde el contenedor de respaldo:

```bash
# Definir un alias y ver el uso (no imprime claves)
docker exec inventario-backup_minio-1 sh -c 'mc alias set l http://minio:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null && mc du l/$S3_BUCKET'
# Versionado y cifrado
docker exec inventario-backup_minio-1 sh -c 'mc alias set l http://minio:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null && mc version info l/$S3_BUCKET && mc encrypt info l/$S3_BUCKET'
```

### Worker (tareas de fondo)

**Archivos:** `backend/api/src/Tareas/`.

Es la misma imagen que la API, pero ejecuta `messenger:consume scheduler_tareas`.

| Tarea | Cada | Qué hace |
|---|---|---|
| `email_outbox` | 15 s | Envía la cola de correos, con reintentos |
| `close_inventory_counts` | 60 s | Termina los cierres grandes de tomas |
| `ad_sync` | 60 s | Revisa si toca sincronizar Active Directory (`AD_SYNC_INTERVAL_MINUTES`) |
| `operational_alerts` | 5 min | Revisa respaldos, disco, correo y tomas, y genera alertas |
| `security_housekeeping`, `purge_security` | 6 h | Limpia tokens, sesiones y datos vencidos |

Para ejecutar una a mano: `docker exec inventario-worker_php-1 php bin/console app:tareas:ejecutar <nombre>`.

### Actualización en vivo (Mercure)

**Archivos:** `backend/api/src/Realtime/`, `backend/docker/Caddyfile`, `frontend/src/api/liveUpdates.ts`, `frontend/src/hooks/useLiveRefresh.ts`.

Lo que cambia una persona lo ven las demás al instante, sin recargar la página.

- **Quién avisa:** al terminar con éxito cualquier escritura de la API (POST, PUT, PATCH o DELETE), ya confirmada la transacción, la API publica qué ruta cambió (por ejemplo `core/activos/…`). También avisan las tareas del worker que hicieron algo, como la sincronización con el AD. El aviso no lleva datos: cada navegador vuelve a pedir lo que muestra por la API, con sus propios permisos y su sede.
- **El hub:** Mercure, incluido en FrankenPHP (gratuito, sin servicio externo), corre en su propio contenedor `mercure` (`backend/docker/Mercure.Caddyfile`, misma imagen que la API). Caddy le pasa `/.well-known/mercure`, y todas las copias de la API y el worker publican en él (`MERCURE_HUB_URL`). Si se reinicia, los navegadores se reconectan y recargan una vez.
- **Quién escucha:** solo quien tiene sesión. La API entrega una cookie `HttpOnly` al iniciar sesión y en cada renovación. Esa cookie permite escuchar el tema general y el tema propio de la persona.
- **Tema propio:** cerrar las sesiones de alguien, cambiarle el rol o darle una excepción de MFA le llega a sus pestañas abiertas. Estas comprueban la sesión en el acto; si ya no vale, salen.
- **En el navegador:** cada pantalla que carga datos usa `useLiveRefresh(cargar)` o `useLiveTick()`. Varios avisos seguidos causan una sola recarga; en una pestaña oculta, la recarga espera a que vuelva a verse. Un formulario con cambios sin guardar no se pisa. Tras un corte de conexión, todas las pantallas recargan una vez.
- **Si el hub falla:** la escritura no se afecta (se registra `realtime.publish_failed`). Tras una falla, ese proceso de la API deja de publicar 30 s, para no demorar cada escritura esperando al hub. Los avisos de una misma petición salen a la vez, con un tope de 3 s. El chequeo de sesión cada 30 s sigue funcionando como respaldo.
- **Duración del permiso:** la cookie de escucha vence a los minutos del token de acceso más 15, o antes si la inactividad de la sesión es menor. Mientras la sesión siga abierta, los avisos no se cortan: cuando el hub cierra el canal porque la cookie venció, el navegador renueva la sesión y se reconecta en el acto, también con la pestaña oculta o sin actividad. Como máximo hay una renovación por minuto, así un hub caído no provoca una renovación cada pocos segundos. El cierre por inactividad lo sigue decidiendo el temporizador de la pantalla, que cierra la sesión y detiene los avisos.
- **Respuestas fuera de orden:** las listas usan `useLatestRequest`, así que una respuesta vieja que llega tarde no reemplaza la de la búsqueda o el filtro actuales.
- **Clave:** `MERCURE_JWT_SECRET` en `deploy/.env` (la crea `generar_env.sh`).
- **Lecturas en memoria:** el navegador guarda hasta 60 s cada lectura de la API (`frontend/src/api/cache.ts`), así volver a una pantalla es instantáneo. Toda escritura propia y todo aviso en vivo la vacían, de modo que nunca se muestra un dato viejo después de un cambio. No se guardan `/me`, `/login` ni las descargas.

### Estado del sistema

**Archivos:** `backend/api/src/Operations/`, `backend/api/src/Controller/SystemStatusController.php`, `frontend/src/features/system-status/`.

Una pantalla solo para el administrador del sistema (`/config/estado`): servicios, procesador y memoria por servicio, respaldos, réplica, disco, base de datos, correo, versión, el destino de los respaldos y las instancias de la aplicación. No muestra datos del inventario, rutas ni claves.

| Dato | Quién lo mide | Cada cuánto |
|---|---|---|
| Servicios, procesador y memoria | `ha_agente` (`docker ps` y `docker stats`), en el volumen `ha_estado` | 5 s y 15 s |
| Respaldos, disco y tamaño de la base | El worker (`SystemResources`), en `ha_estado/recursos.json` | 5 min |
| Cola de correo | La API, al abrir la pantalla | 1 min |

- **La API no ve los respaldos:** atiende la red, así que solo lee la medición que dejó el worker.
- **Tamaño de la base:** `INV_SYSTEM_PKG.used_bytes` devuelve solo el total del esquema; el usuario de ejecución no recibe otro permiso. Al 80 % de los 12 GB de Oracle XE se abre el aviso `DATABASE_NEAR_LIMIT`.

### Destino de los respaldos

**Archivos:** `backend/api/src/BackupReplica/`, `backend/api/src/Controller/BackupDestinationController.php`, `backend/deploy/backup/replicar.sh`, `frontend/src/features/system-status/`. Prueba contra servidores reales: `backend/herramientas/qa/replica.sh`.

- **La API no se conecta al destino.** Valida los datos, pide de nuevo la contraseña, audita el cambio sin la clave (`BACKUP_DESTINATION_CHANGED`) y deja el pedido en el volumen `replica_estado`. `backup_replica` lo prueba: conecta, escribe, lee y borra. Solo entonces reemplaza al anterior.
- **Aislamiento:** `backup_replica` no está en la red de Oracle, Redis y MinIO ni en la de la API, y monta los respaldos en solo lectura. No se aceptan como destino los servicios internos.
- **Secretos:** viven solo en ese volumen, en un archivo con permisos `0600`. La API nunca los devuelve, y cualquier cambio exige escribirlos de nuevo: no se puede apuntar una clave guardada hacia otro servidor. No están en la base, para que un servidor recuperado no escriba sobre los respaldos del original.
- **Identidad del servidor SFTP:** se fija al aceptarlo. Si cambia, la copia se detiene con `HOST_KEY_CHANGED`.
- **Cifrado:** al destino de la pantalla no se envía nada sin la clave de cifrado de la réplica.
- **Vigilancia:** el servicio escribe cada 2 s su estado. Con 15 minutos sin una copia correcta, o si el servicio se detiene, se abre `BACKUP_REPLICA_FAILING`.

### Alta disponibilidad (instancias de la aplicación)

**Archivos:** `backend/api/src/HighAvailability/`, `backend/api/src/Controller/HighAvailabilityController.php`, `backend/deploy/ha/agente.sh`, `frontend/src/features/system-status/`.

El administrador del sistema elige en **Configuración → Estado del sistema** cuántas instancias de la API y del frontend corren en el servidor (1 a 4, según la memoria del equipo). No son respaldos: todas usan los mismos datos. Con dos o más, si una falla las demás siguen atendiendo y la caída no se nota.

- **Quién toca Docker:** nunca la API. La API valida la elección, pide de nuevo la contraseña, la audita (`HA_PLAN_CHANGED`) y deja una línea `copias=<n> pedido=<uuid>` en el volumen `ha_estado`. El contenedor `ha_agente` (CLI de Docker, sin red, de solo lectura) la lee y ejecuta un único comando fijo: `docker compose up --no-recreate` de `api_php` y `frontend` con esas copias.
- **Estado en pantalla:** el agente escribe cada 5 s el estado de cada contenedor y los recursos del equipo. Si deja de escribir, la pantalla avisa y no ofrece cambios.
- **Vigilancia:** si corren menos copias de las elegidas (alguien detuvo una), el agente las levanta otra vez, como mucho una vez por minuto.
- **Reparto:** Caddy pregunta al DNS de Docker cada 2 s qué copias hay (`dynamic a`), envía a la menos ocupada y reintenta en otra si una no responde.
- **Despliegues:** `desplegar.sh` lee la elección del volumen, así que un despliegue no vuelve a una copia.
- **Lo que sigue siendo único:** Oracle, MinIO, Redis, Caddy, el worker y el hub. Se reinician solos y se respaldan; ante la caída del equipo completo, `instalacion.sh recuperar` en otro.
- **Probado (2026-12-07):** con dos copias, 240 peticiones seguidas mientras se mataba una copia de la API y una del frontend: las 240 respondieron 200.

### Correo (SMTP o Microsoft Graph)

El código escribe en la cola `SYS_EMAIL_OUTBOX` **después** de confirmar la transacción, y el worker envía. Si el correo falla, reintenta (`OUTBOX_MAX_ATTEMPTS`) y el negocio no se detiene. Los códigos de un solo uso (MFA, recuperación de clave) no pasan por la cola, para no guardarlos.

Se configura en *Configuración* desde la aplicación, o con `SMTP_*` en `deploy/.env` como respaldo. **Hoy `SMTP_HOST` está vacío: no sale ningún correo.**

### Active Directory y SSO

**Código:** `backend/api/src/Directorio/` y `backend/api/src/Autenticacion/Sso.php`.
- **AD (LDAPS o StartTLS):** el administrador del sistema lo configura en *Directorio*; la cuenta de servicio se guarda cifrada. Sincroniza personas y puede desactivar las que ya no existen (`AD_SYNC_DEACTIVATE`).
- **SSO (Microsoft o Google):** se activa con `SSO_ENABLED` y `SSO_*`. Hoy está apagado.

### Respaldos

| Qué | Cómo | Pérdida máxima | Retención |
|---|---|---|---|
| Oracle | Data Pump (`.dmp`) cada hora, verificado por su log | 1 hora | Todos 48 horas; luego uno por día hasta 14 días |
| Adjuntos | `mc mirror --watch`, sin propagar borrados | Segundos | Todo |
| Réplica externa | `rclone copy` cada minuto, sin propagar borrados | — | 30 días |

Se guardan en `BACKUP_DIR`. **Una réplica en otro disco del mismo equipo no basta:** si el equipo se pierde, se pierden los dos. Póngala en un NAS, en otro equipo o en la nube; *Estado del sistema* avisa si falta.

**Los volcados no van cifrados** (Oracle XE no incluye el cifrado de Data Pump). Solo los leen el usuario de la base y `root` del servidor. Para proteger un disco robado o desechado, cifre el disco donde está `BACKUP_DIR` y el de la réplica: LUKS en Linux, BitLocker en Windows. Los documentos de identidad y los secretos sí van cifrados dentro de la base.

**Restaurar Oracle (destructivo).** Desde `backend/deploy`, definiendo antes `D='docker compose -p inventario --env-file .env --env-file .env.php'`:

```bash
$D stop api_php worker_php
$D run --rm --no-deps --entrypoint /bin/bash -e CONFIRMAR=SI backup_db /backup/restaurar_db.sh inventario_AAAAMMDD_HHMMSS.dmp
$D up -d migrador api_php worker_php     # el migrador repone VPD y permisos
```

**Restaurar adjuntos:** `$D run --rm --entrypoint /bin/sh backup_minio /backup/restaurar_minio.sh`.

### Configuración y secretos

| Archivo | En Git | Contiene |
|---|---|---|
| `backend/deploy/.env` | **No** | Claves de Oracle, Redis, MinIO, cifrado, SMTP; dominio, carpeta de respaldos |
| `backend/deploy/.env.php` | **No** | `APP_SECRET`, `FRANKENPHP_WORKERS` |
| `backend/deploy/docker-compose.yml` | Sí | Servicios y la lista de variables con sus valores por defecto |
| `backend/api/.env` | Sí | Plantilla de desarrollo, sin secretos reales |

Variables que **no se pueden perder ni cambiar a la ligera:** `FIELD_ENCRYPTION_KEY` (claves de licencia e integraciones), `MINIO_KMS_SECRET_KEY` (adjuntos), `SECRET_KEY` y `HMAC_KEYS` (sesiones y huellas). Sin ellas, los datos cifrados no se pueden recuperar. Guárdelas en un gestor de contraseñas, fuera del equipo.

## 5. Cómo viaja una petición

Ejemplo: el administrador de TI confirma un ingreso.

```mermaid
sequenceDiagram
    participant F as React
    participant C as Caddy
    participant L as Listeners de Symfony
    participant GC as GoodsReceiptController
    participant S as GoodsReceiptService
    participant O as Oracle
    F->>C: POST /api/v1/goods-receipts/15/confirm + token
    C->>L: HTTPS terminado; agrega X-Real-IP
    L->>L: request id, límite de peticiones
    L->>O: valida token, usuario y sesión; fija el contexto VPD
    L->>GC: rol permitido según Autenticado
    GC->>S: datos validados y usuario
    S->>O: transacción: líneas, activos, kardex, auditoría
    O-->>S: VPD filtra por sede; disparador sella el kardex
    S-->>GC: resultado; correo a la cola tras el commit
    GC-->>F: JSON; se quitan los costos si el rol no los ve
```

Si algo falla, la API responde un **código**, no un texto: `{"detail": "SERIAL_NUMBER_ALREADY_EXISTS"}`. El frontend lo traduce con `api_errors.<CÓDIGO>` de `src/locales/*.json`. Por eso los códigos no se cambian sin actualizar las traducciones.

Los listados que crecen (ingresos, movimientos, mantenimiento y auditoría) se paginan en el servidor y nunca se cortan sin avisar:

- **Petición:** `skip`, `limit` (hasta 200), `sort` (la clave de una columna) y `sort_dir` (`asc` o `desc`), más los filtros propios de cada listado.
- **Respuesta:** `{"total": <filas que coinciden>, "items": [...]}`.
- **Orden:** cada almacén acepta solo las columnas de su lista cerrada (`Db\OrdenSql`) y desempata por una clave única, para que las páginas no repitan ni salten filas.
- **Pantallas:** las piezas comunes son `useServerPaging` y `useDebouncedValue`; la búsqueda espera a que se deje de escribir.

## 6. Seguridad

### Inicio de sesión

1. `POST /api/v1/login/access-token`: revisa la clave con bloqueo progresivo; si hay MFA, sigue en `/login/2fa/verify`.
2. Entrega un **access token** (JWT de 15 minutos), que el navegador guarda **solo en memoria**, y un **refresh token** en una cookie `HttpOnly`, que JavaScript no puede leer. Así, un XSS no puede robar el refresh.
3. Al vencer, `src/api/axios.ts` lo renueva sin que la persona lo note. Si un refresh ya usado se reutiliza, se trata como robo y se cierra la sesión.
4. **La sesión pertenece al navegador que la abrió** (DPoP, RFC 9449). El navegador crea una llave que no se puede exportar (`src/api/sessionKey.ts`) y con ella firma cada renovación, junto con un reto distinto cada vez. Una cookie copiada a otro equipo recibe `SESSION_KEY_REQUIRED`, queda en la auditoría (`SESSION_KEY_REJECTED`) y no afecta a la sesión verdadera.
   - **Alcance:** protege la renovación. Un access token robado de la memoria serviría hasta que venza, 15 minutos como mucho, y un programa malicioso que controle el propio equipo puede usar la llave sin sacarla de ahí.
   - Un navegador sin soporte, o una sesión abierta antes de la 1.3.2, sigue funcionando sin la llave.
4. Límites de sesión: 2 horas de inactividad y 12 horas en total (configurables).

**Límite de intentos** (`Http/Limite`, `EventListener/LimiteListener`). Se cuenta por cuenta e IP y, además, por IP sola, como recomienda OWASP. Cada intento suma en todos los contadores antes de decidir, así que repartir intentos entre cuentas no esquiva el tope de la IP.

| Acción | Por cuenta e IP | Por IP |
|---|---|---|
| Inicio de sesión | `RATE_LIMIT_LOGIN` (5/minute), según el usuario escrito (sin mayúsculas ni espacios) | `RATE_LIMIT_LOGIN_IP` (30/minute) |
| Código MFA | El mismo límite, según la cuenta del desafío | El mismo tope |
| Pedir restablecer la clave | El mismo límite, según el identificador escrito | El mismo tope |
| Confirmar el restablecimiento | — | El mismo tope |

Así, una persona que se equivoca no bloquea a sus compañeros de la misma oficina (detrás de la misma IP), y un ataque desde una IP contra muchas cuentas se corta igual. El bloqueo progresivo de la cuenta sigue aparte.

**MFA:** lo exigen SUPER_ADMIN, ADMIN_SEGURIDAD y ADMIN_TI (`TWO_FACTOR_REQUIRED_ROLES`), y nadie lo puede apagar (`MFA_CAN_BE_DISABLED=false`). Tiene tres flexibilidades (`Security/Mfa/`):

| Flexibilidad | Cómo funciona | Configuración |
|---|---|---|
| Omitir una vez | En el primer ingreso, la pantalla de configuración ofrece *Omitir por esta vez*: esa sesión sigue sin MFA (con un aviso) y el siguiente ingreso lo exige, sin volver a ofrecerlo | `INV_USUARIO.USU_MFA_Omitido_En` |
| Excepción | El SUPER_ADMIN exime una cuenta hasta una fecha, con motivo, desde *Usuarios y accesos*. Queda en la auditoría | `MFA_EXEMPTION_MAX_DAYS` (30) |
| Recordar el equipo | Al ingresar el código, la persona marca *Recordar este equipo*: en ese navegador solo se pide la contraseña hasta que vence. Se anula al cambiar la contraseña o el secreto MFA, al cerrar todas las sesiones o desde *Seguridad de mi cuenta* | `MFA_REMEMBER_DAYS` (30); tabla `SYS_TRUSTED_DEVICE` |

### Roles

Están en `backend/api/src/Dominio/Roles.php`, con espejo en `frontend/src/utils/roles.ts`. El servidor decide; el frontend solo evita mostrar lo que fallaría.

| Rol | Hace | No hace |
|---|---|---|
| `SUPER_ADMIN` | Usuarios (crear, bloquear con motivo, desbloquear, desactivar), configuración, directorio, MFA. En una instalación nueva designa al responsable de TI (`InitialSetup`) | No ve datos de negocio |
| `ADMIN_SEGURIDAD` | Consulta cuentas y auditoría; cierra sesiones | No modifica cuentas ni ve negocio |
| `ADMIN_TI` | Todo el inventario, catálogos, aprobaciones, cierre | No aprueba lo propio |
| `TECNICO` | Confirma ingresos, completa series, movimientos, mantenimiento, tomas | No ve costos; no da de alta directa |
| `AUDITOR` | Lee inventario y auditoría | No modifica |
| `CONSULTA` | Lee inventario | No ve costos ni personas |
| `COMPRAS` | Registra ingresos, proveedores, stock, cierre, exportes | No opera el inventario |
| `ESCANER` | Consulta el equipo escaneado, sin costos | No cambia nada por sí mismo: cada cambio lo autoriza un técnico con su código de operador |

Una cuenta puede sumar **funciones adicionales** de una lista cerrada (`Dominio/ExtraFunction.php`); solo se ofrecen las que su rol puede recibir. **El administrador del sistema y el de seguridad pueden registrar a un empleado** solo como parte de crearle la cuenta, porque puede no estar registrado aún; editarlo o darlo de baja es de TI.

**Sello de la auditoría** (`Security/AuditSeal.php`): cada hora se firma el tramo nuevo de la auditoría con una clave que no está en la base. Si alguien modifica o borra registros por fuera de la aplicación, aparece el aviso *La auditoría no coincide con su sello*. Se comprueba a mano con `php bin/console app:audit:verify`.

**Cómo se declara en el código.** Se suman los dos atributos, el de la clase y el del método:

```php
#[Route('/api/v1/core')]
#[Autenticado(roles: Roles::LECTURA_EXISTENCIAS)]   // para leer el módulo
final readonly class CoreController
{
    #[Route('/activos', methods: ['POST'])]
    #[Autenticado(roles: Roles::ADMIN)]             // y además, para crear
    public function crear(Request $request): JsonResponse
```

**Funciones adicionales.** `App\Dominio\ExtraFunction` es la lista cerrada, con los roles que admite cada una (espejo: `EXTRA_FUNCTIONS` en `roles.ts`). Una ruta las declara junto a sus roles: `#[Autenticado(roles: Roles::ADMIN, functions: [ExtraFunction::ManageModels])]`. Se guardan en `SEC_ACCOUNT_FUNCTION`, que solo se escribe con permisos elevados, y se leen de la base en cada petición: el token solo las lleva para que la interfaz muestre u oculte. Las rutas sin `functions` no cambian para nadie. `ExtraFunctionsTest` fija qué escrituras abre cada función; una ruta nueva exige actualizarla.

### Alcance por sede (VPD)

Un usuario solo ve las sedes que tiene asignadas, salvo que tenga alcance global.

- **Capa 1, aplicación:** `Seguridad/Alcance.php` agrega el filtro a las consultas.
- **Capa 2, Oracle:** las políticas VPD (`Esquema/PoliticasVpd.php`) agregan el `WHERE` automáticamente. Un `SELECT` sin filtro tampoco ve otras sedes, y tampoco se puede escribir fuera de ellas.

Ambas leen el mismo predicado de `INV_VPD_PREDICADO`, así que no pueden diferir. **Al agregar una tabla con datos por sede hay que agregar su política.** `$this->alcance->elevado(...)` salta el filtro: úselo solo para reglas que deben ver todo, como comprobar una serie repetida.

### Otras protecciones

| Protección | Dónde |
|---|---|
| Costos ocultos a `TECNICO` y `CONSULTA` en cualquier respuesta | `EventListener/OcultarCostosListener.php` |
| Reintentos sin duplicar (`Idempotency-Key`) | `Http/IdempotencyListener.php`, `Db/IdempotencyCommitMiddleware.php` |
| Borrado lógico y bloqueo del borrado físico | `Db/LogicalDelete.php`, disparadores `TRG_BL_*` |
| Límites de peticiones por ruta (`#[Limite('30/minute')]`) | `EventListener/LimiteListener.php` |
| Cifrado de claves de licencia e integraciones | `Seguridad/CifradoCampos.php` |
| Celdas seguras en CSV y Excel (evita inyección de fórmulas) | `Documentos/CeldaSegura.php` |
| Validación del tipo real de un archivo subido | `Adjuntos/TiposArchivo.php` |

### Concurrencia e idempotencia

| Riesgo | Cómo se evita | Dónde |
|---|---|---|
| Dos operaciones sobre el mismo registro a la vez | La fila se bloquea (`SELECT … FOR UPDATE`) antes de leer su estado; varios activos se bloquean siempre en el mismo orden, sin interbloqueos | `Activos::bloquearEnOrden`, ingresos, tomas, licencias, consumibles, aprobaciones |
| Dos personas editan el mismo registro (la segunda deshace sin saberlo lo que guardó la primera) | Concurrencia optimista. Cada tabla editable tiene `ROW_VERSION`, y el disparador `TRG_RV_<TABLA>` lo sube en cada `UPDATE`, lo haga un formulario, una asignación o la sincronización del directorio. Las columnas de rutina (inicio de sesión, stock, cupos usados, sello de sincronización) no cuentan como edición. Cada registro llega con `row_version`, y el formulario la devuelve como `If-Match`. Si el registro cambió, el servidor responde 412 `RECORD_CHANGED_BY_ANOTHER_USER` sin escribir nada. Lo compara dos veces: al llegar la petición (respuesta rápida) y, con la fila bloqueada, al empezar la transacción (nadie guarda entre la comprobación y la escritura). Sin `If-Match` no se comprueba nada (edición en lote, scripts) | `#[Versioned]` en la ruta, `Http/RowVersionListener.php`, `Db/RowVersions.php`, `Db/Transaccion.php`, `api/rowVersion.ts` |
| Contadores (stock, cupos) | Actualización condicional (`… WHERE stock >= :n`) que falla si otro ya lo consumió | `Consumibles`, `Software` |
| Duplicados (serie, código, hostname, mes cerrado) | Índices únicos en la base | Migraciones |
| Foto del cierre mensual descuadrada | El cálculo corre en una transacción `READ ONLY` (todas las consultas ven el mismo instante, sin bloquear a nadie). Después, el cierre y su auditoría se guardan en una transacción corta, y la clave única del periodo deja pasar uno solo de dos cierres simultáneos. No se usa `SERIALIZABLE`: Oracle la aborta con ORA-08177 cuando otra sesión confirma un cambio en una fila que luego se escribe | `CierreMensual::cerrar` |
| Doble clic, reintento tras un corte | El frontend envía una `Idempotency-Key` en cada escritura y comparte las peticiones idénticas en curso. El servidor reserva la clave, marca `APPLIED` **en el mismo commit** de la operación y guarda la respuesta: un reintento recibe esa respuesta y nunca se ejecuta dos veces. La respuesta se guarda cifrada y dura 24 horas | `api/axios.ts`, `Http/IdempotencyListener.php` |

### Borrado lógico

Eliminar un registro de negocio (catálogos, ubicaciones, proveedores, consumibles, software, licencias, mantenimientos, adjuntos, kits) lo **archiva** con Oracle In-Database Archiving (`ROW ARCHIVAL`): la fila conserva sus datos y referencias, ninguna consulta la ve y los respaldos la guardan con su estado (`Db/LogicalDelete.php`). Si otro registro vigente lo usa, no se elimina (409). Lo que se iba con él en cascada se archiva también; los vínculos entre registros (sedes de un usuario, compatibilidades) se quitan. Durante una petición, un `DELETE` físico sobre esas tablas lo rechaza la base (`ORA-20006`). Para ver lo archivado como dueño: `ALTER SESSION SET ROW ARCHIVAL VISIBILITY = ALL`.

Quedan con borrado físico solo los datos técnicos que vencen (tokens, códigos de un solo uso, sesiones, claves de idempotencia, correos ya enviados), los vínculos que se reescriben al editar (renglones de un kit, compatibilidades, especificaciones permitidas) y la foto de perfil, que es un dato personal.

### Correo de la cuenta y correo del empleado

`INV_PERSONA.PER_Email_Corporativo` identifica al empleado (único; Microsoft, Google y directorio). `INV_USUARIO.USU_Notification_Email` es el buzón de la cuenta: opcional, se repite y solo recibe mensajes. El correo efectivo es el de la cuenta o, si falta, el del empleado. Las cuentas de administración sin empleado llevan en su ficha una dirección `@interna.invalid`, que nunca recibe correo, y ceden el real al registrar a su dueño (`App\Organizacion\AccountMailbox`).

## 7. Modelo de datos

Son unas 80 tablas. Los prefijos dicen a qué pertenecen: `INV_` inventario, `SYS_` sistema, `PUR_` ingresos, `CAT_` reglas de catálogo, `TRC_` cierres.

```mermaid
erDiagram
    INV_ACTIVO }o--|| INV_MODELO : es
    INV_MODELO }o--|| INV_MARCA : de
    INV_ACTIVO }o--|| INV_TIPO_ACTIVO : clasifica
    INV_ACTIVO }o--|| INV_ESTADO_OPERATIVO : esta_en
    INV_ACTIVO }o--|| INV_SEDE : pertenece
    INV_ACTIVO }o--o| INV_PROVEEDOR : compra
    INV_ACTIVO ||--o{ INV_ESPECIFICACION : tiene
    INV_ACTIVO ||--o{ INV_MOVIMIENTO : custodia
    INV_MOVIMIENTO }o--o| INV_PERSONA : a
    INV_ACTIVO ||--o{ INV_MANTENIMIENTO : repara
    INV_ACTIVO ||--o{ INV_KARDEX : historial
    INV_ACTIVO ||--o{ INV_ADJUNTO : archivos
    INV_ACTIVO ||--o{ INV_APROBACION : solicitudes
    PUR_GOODS_RECEIPT ||--|{ PUR_GOODS_RECEIPT_LINE : lineas
    PUR_GOODS_RECEIPT }o--|| INV_PROVEEDOR : de
    PUR_GOODS_RECEIPT_LINE ||--o{ PUR_GOODS_RECEIPT_UNIT : unidades
    PUR_GOODS_RECEIPT_UNIT }o--o| INV_ACTIVO : crea
    INV_CONSUMIBLE ||--o{ INV_MOVIMIENTO_CONSUMIBLE : stock
    INV_SOFTWARE ||--o{ INV_LICENCIA : licencias
    INV_LICENCIA ||--o{ INV_LICENCIA_CLAVE : claves
    INV_TOMA_INVENTARIO ||--o{ INV_TOMA_LECTURA : lecturas
    INV_USUARIO }o--o{ INV_SEDE : alcance
```

| Grupo | Tablas | Para qué |
|---|---|---|
| Activos | `INV_ACTIVO`, `INV_ESPECIFICACION`, `INV_INSTALACION`, `INV_MODELO`, `INV_MARCA`, `INV_TIPO_ACTIVO` | La ficha de cada equipo y sus componentes |
| Custodia | `INV_MOVIMIENTO`, `INV_PERSONA`, `INV_DEPARTAMENTO` | Quién tiene cada activo |
| Ubicación | `INV_PAIS` → `INV_ESTADO` → `INV_MUNICIPIO` → `INV_SEDE` → `INV_EDIFICIO` → `INV_NIVEL` → `INV_AREA` | Dónde está |
| Ingresos | `PUR_GOODS_RECEIPT`, `_LINE`, `_UNIT`, `_EVENT` | Lo recibido y su historia |
| Consumibles | `INV_CONSUMIBLE`, `INV_MOVIMIENTO_CONSUMIBLE` | Stock y costo promedio |
| Software | `INV_SOFTWARE`, `INV_LICENCIA`, `INV_LICENCIA_CLAVE` | Cupos, claves y cuentas |
| Control | `INV_KARDEX`, `INV_KARDEX_SELLO`, `INV_APROBACION`, `INV_AUDITORIA_SISTEMA`, `TRC_MONTH_END_CLOSE` | Historial, aprobaciones, auditoría, cierres |
| Tomas | `INV_TOMA_INVENTARIO`, `INV_TOMA_LECTURA`, `INV_FALTANTE` | Conteo físico |
| Sistema | `INV_USUARIO`, `INV_USUARIO_FOTO`, `SYS_SESION`, `SYS_EMAIL_OUTBOX`, `SYS_CONFIGURACION`, `SYS_IDEMPOTENCY_KEY`, `SYS_OPERATIONAL_ALERT` | Cuentas y operación |

Las órdenes de compra se gestionan por correo: el ingreso solo guarda su código (`GRC_PURCHASE_ORDER`, por ejemplo `OCGT260007`: OC, país de la sede, año y 4 dígitos). Las tablas del módulo retirado se borraron el 2026-12-10.

Cada ingreso tiene un **origen** (`INV_ORIGEN_INGRESO`: compra, caja chica, donación, garantía o los que agreguen Compras y TI), y sus columnas dicen qué exige: orden, factura, proveedor, donante, adjunto o equipo reemplazado, si tiene valor contable y con qué condición entra el equipo. Al confirmar una garantía se pide la baja del equipo reemplazado, que aprueba otro administrador de TI.

### Estados de un activo

Definidos en `Inventario/EstadosActivo.php`.

```mermaid
stateDiagram-v2
    [*] --> EnBodega: ingreso, alta o importación
    EnBodega --> Asignado: entrega
    EnBodega --> Instalado: área compartida
    EnBodega --> EnReparacion: ticket
    EnBodega --> EnTransito: transferencia
    EnBodega --> Baja: aprobada
    Asignado --> EnBodega: devolución
    Asignado --> Asignado: cambio de persona
    Asignado --> EnTransito
    Asignado --> EnReparacion
    Instalado --> EnBodega
    Instalado --> EnReparacion
    Instalado --> EnTransito
    EnReparacion --> EnBodega
    EnReparacion --> Instalado
    EnReparacion --> Baja
    EnTransito --> EnBodega
    Baja --> EnBodega: reversión
```

### Dónde está cada equipo: bodega, persona o área

Todo equipo que no está de baja tiene un área (`ARE_Area_Ubicacion`), y siempre hay a quién preguntar por él:

| Situación | Dónde está | Quién responde |
|---|---|---|
| En bodega | Una bodega de su sede: área cuyo tipo es `BODEGA` | TI de la sede |
| Asignado a una persona | El área donde trabaja la persona | Esa persona, con acta firmada |
| Instalado para uso general (sala, recepción, impresora de piso) | El área donde está instalado | La persona responsable, **obligatoria** al instalar (`AREA_INSTALLATION_NEEDS_RESPONSIBLE`); no cuenta como custodia |

`App\Ubicacion\Bodegas` aplica la regla:

- El alta, el ingreso por Compras y la importación ponen el equipo en la bodega de su sede. Si la sede no tiene una, la crea («Bodega de TI» en «Edificio principal», piso 1) y lo deja en la auditoría. Se puede elegir otra bodega de la misma sede. Un área que no es bodega se rechaza con `AREA_IS_NOT_A_WAREHOUSE` y la de otra sede con `WAREHOUSE_OF_ANOTHER_SITE`.
- La devolución, la salida de una persona, el retiro de un área, el fin de una reparación y el retiro de un componente devuelven el equipo a una bodega. Sin elegir, a la de su sede.
- La edición en lote solo cambia de bodega lo que está en bodega. Lo asignado o instalado se mueve con su propia operación (`ASSET_LOCATION_FOLLOWS_CUSTODY`, `ASSET_LOCATION_FOLLOWS_INSTALLATION`).
- Solo la baja deja el equipo sin área, porque sale del inventario.

Así toda toma física de un área, incluida la bodega, espera a todos sus equipos. `Version20261221000000` ubicó en la bodega de su sede a los equipos que habían quedado sin área, con una línea `CAMBIO_DATOS` en el kardex por cada uno.

Aparte del estado, un activo puede estar **por completar** (`ACT_Pending_Completion`): entró por un ingreso y le falta la serie. Mientras tanto no se asigna ni se espera en una toma.

### Kardex con sello encadenado

`INV_KARDEX` registra cada entrada, salida y cambio. El disparador `TRG_KARDEX_SELLAR` calcula un hash de cada fila más el hash de la anterior, como una cadena. Si alguien altera una fila, incluso directamente en la base, la verificación lo detecta. La aplicación no puede actualizar ni borrar esas filas.

## 8. Flujos de negocio

### Entrada: ingreso a bodega

```mermaid
stateDiagram-v2
    [*] --> REGISTERED: Compras registra
    REGISTERED --> CANCELLED: Compras cancela
    REGISTERED --> CONFIRMED: TI confirma, sin diferencias
    REGISTERED --> PENDING_APPROVAL: TI confirma, con diferencias
    PENDING_APPROVAL --> CONFIRMED: otro administrador aprueba
    PENDING_APPROVAL --> REGISTERED: rechaza
    CONFIRMED --> COMPLETED: técnico completa las unidades
```

| Paso | Quién | Qué ocurre | Código |
|---|---|---|---|
| Registrar | Compras | Proveedor, factura, líneas, costo y archivo. Nada entra aún | `GoodsReceiptService::register` |
| Confirmar | TI | Cuenta y clasifica cada línea: activo, consumible, licencia o no inventariable. Crea activos *por completar*, suma stock y crea licencias | `::confirm` |
| Aprobar | Otro admin. | Solo si hubo diferencias | `::approveDifference` |
| Acta | Compras | Descarga el acta de recibido | `ActasController` |
| Completar | Técnico | Serie, especificaciones y etiqueta | `::completeUnit` |

**Excepciones:** *Nuevo activo* (`Activos::crear`) e *Importar* (`Importacion/ImportacionActivos.php`, cerrado con el primer cierre mensual).

### Vida del activo

| Flujo | Qué hace | Código |
|---|---|---|
| Entrega o préstamo | Registra custodio, cambia a Asignado, kardex y acta | `Inventario/Movimientos.php` |
| Devolución, transferencia | Cierra la custodia y cambia el estado | `Movimientos.php` |
| Salida de una persona | Devuelve en lote lo que tiene | `Movimientos.php`, `OperacionesLote.php` |
| Mantenimiento | Abrir pasa a En Reparación; cerrar devuelve a Asignado, Instalado o En Bodega según tenía | `Inventario/Mantenimientos.php` |
| Componentes | Instala un activo dentro de otro; al retirarlo vuelve a En Bodega | `Inventario/Instalaciones.php` |

### Salida: baja

1. El administrador solicita la baja (`Solicitudes.php`). No cambia nada todavía.
2. Otro administrador la aprueba en *Aprobaciones*.
3. `Aprobaciones.php` vuelve a validar y ejecuta `BajaDeActivos::darDeBaja`. Si la operación ya no es válida, no se hace nada y sigue pendiente.

Para pérdida o robo no hace falta devolver antes: la custodia se cierra al aprobar.

### Control

| Flujo | Qué hace | Código |
|---|---|---|
| Toma física | Lee códigos; marca lo encontrado, lo que está en otra sede y lo que no apareció, que queda como faltante | `Inventario/Tomas.php`, `Faltantes.php` |
| Cierre mensual | Congela valores: saldo, altas, bajas, consumibles, licencias, mantenimiento. El saldo inicial de un mes es el final congelado del anterior; lo que cambió después aparece aparte como ajuste. Un ADMIN_TI puede reabrirlo con motivo: la foto anterior se conserva y se avisa al auditor y a los demás ADMIN_TI | `Inventario/CierreMensual.php` |
| Bandeja de pendientes | Lista lo que requiere atención según el rol | `Inventario/Reportes.php` (`atencion`) |
| Calidad de datos | Lo que falta o no cuadra y los registros que parecen repetidos, según el rol | `DataQuality/` |

## 9. Cómo leer el código

### Backend (`backend/api/src`)

```
Controller/     Puerta HTTP: rutas, permisos y validación de entrada. Sin lógica de negocio.
Inventario/     Reglas del inventario: Activos, Movimientos, Kardex, Tomas, Aprobaciones…
GoodsReceipt/   Módulo por capas: Domain, Application, Infrastructure. Es el modelo para código nuevo.
Seguridad/      Tokens, contraseñas, alcance y cifrado.
Autenticacion/  Sesiones, MFA y SSO.
EventListener/  Lo que pasa en cada petición: autenticación, límites, errores, costos.
Esquema/        Migrador, VPD, disparadores y permisos.
Db/             Conexión, transacciones y traducción de errores de Oracle.
Crud/, Catalogo/  Catálogos genéricos (marcas, tipos, etc.).
Documentos/     PDF, Excel, CSV, actas y etiquetas.
Correo/, Notificaciones/, Tareas/  Correos, reglas de aviso y tareas de fondo.
Adjuntos/       Archivos y su almacén.
Directorio/, Integracion/  Active Directory y configuraciones externas.
Operations/, Reporting/  Salud, alertas y reportes.
```

**Para seguir cualquier función:**

1. Busque la ruta: `grep -rn "'/activos'" backend/api/src/Controller`.
2. Lea en el `#[Autenticado]` quién puede usarla.
3. El método valida con `Entrada` y llama a un servicio (`$this->activos->crear(...)`).
4. En el servicio están las reglas: suele usar `transaccion->ejecutar`, SQL explícito, `kardex->registrar` y `gobierno->registrarAuditoria`.
5. Busque el código de error en `backend/api/tests/Integracion/`: las pruebas describen el comportamiento esperado.

**Convenciones:**
- SQL explícito con DBAL, sin ORM.
- Los errores se lanzan con `throw new ErrorApi(409, 'CODIGO')`.
- Los correos y efectos externos van en `alConfirmar`: no ocurren si la transacción se revierte.
- El código antiguo está en español (`Activos.php`); el nuevo, en inglés y por capas (`GoodsReceipt/`).

### Frontend (`frontend/src`)

```
App.tsx          Todas las rutas, con los roles de cada una.
router/          ProtectedRoute y navigation.ts (el menú).
features/<área>/ Una carpeta por área: páginas, diálogos y su servicio de API.
components/      Compartidos; components/ui/ es la base (DataTableShell, Dialog, DateField…).
api/             axios.ts (token y renovación), errors.ts, servicios comunes.
context/         Sesión, configuración, preferencias y espacio de trabajo.
hooks/           usePermissions, useCatalogo, useUnsavedChanges…
utils/           acciones.ts (qué acciones ofrece cada estado), roles.ts, fechas…
locales/         es.json, en.json, it.json.
types/           Tipos de la API.
```

**Para seguir una pantalla:**

1. Busque la ruta en `App.tsx` y abra el componente (`/ingresos` → `features/goods-receipts/GoodsReceiptsPage.tsx`).
2. Las llamadas están en el servicio de la carpeta (`goodsReceiptService.ts`).
3. El texto visible usa `t('clave')`: busque la clave en `locales/es.json`.
4. Los permisos salen de `usePermissions()`.

**Convenciones:**
- Importe `Dialog` de `components/ui/Dialog`: avisa antes de perder datos y se adapta al móvil.
- Toda fecha usa `DateField`, y toda tabla, `DataTableShell`.
- Las fechas se muestran con `utils/dates.ts` (`formatDate`, `formatDateTime`, `formatTime`, `formatRelativeDate`), en el idioma de la aplicación y no en el del navegador: `07 dic 2026` y `07 dic 2026, 10:41 p. m.` en español (es-GT), `Dec 07, 2026, 10:41 PM` en inglés, `07 dic 2026, 22:41` en italiano. Nunca `toLocaleString()` suelto ni la fecha ISO cruda.
- Un filtro «desde/hasta» envía el inicio o el fin del día **local** (`localDayStartIso`, `localDayEndIso`), con zona; una fecha sin zona la API la lee como UTC.
- Se trata al usuario de **usted** en los tres idiomas (en italiano, *Lei*), también en mensajes de error y correos.
- Los botones que solo tienen ícono llevan `aria-label` (el mismo texto del tooltip).
- En el teléfono, `DataTableShell` muestra tarjetas: la columna con `phone: 'title'` es el título y las de `phone: 'emphasis'` van resaltadas.
- Todo texto nuevo va en los tres idiomas y sigue el [glosario](GLOSARIO.md).

### Cómo agregar algo

| Quiero… | Toque |
|---|---|
| Una columna | Migración nueva en `api/migrations/` y las consultas afectadas, en el mismo cambio |
| Una tabla por sede | Migración, permisos y política en `Esquema/PoliticasVpd.php` |
| Una ruta | Controlador con `#[Autenticado]`, servicio y prueba en `tests/Integracion/` |
| Un formulario que edita un registro | `#[Versioned('<TABLA>', '<CLAVE>')]` en la ruta. La tabla va en `Db/RowVersions::TABLES` con su migración de `ROW_VERSION`, y la respuesta incluye `row_version` (`Esquema::version`). El formulario envía `withRowVersion(cambios, registroAbierto)` |
| Una acción que requiere aprobación | `Solicitudes.php`, un `case` en `Aprobaciones.php` y `types/aprobaciones.ts` |
| Una página | Componente en `features/`, ruta en `App.tsx`, entrada en `navigation.ts` y textos en los tres idiomas |
| Una tarea periódica | Clase que implemente `TareaPeriodica` en `Tareas/` |

## 10. Trabajar con el sistema

Todo corre en Docker: en el equipo solo hace falta Docker y Git Bash.

| Tarea | Comando |
|---|---|
| Desplegar | `cd backend && bash herramientas/desplegar.sh` |
| Ver el estado | `bash herramientas/desplegar.sh estado` |
| Pruebas del backend en producción | `CONFIRMAR=SI bash herramientas/pruebas_produccion.sh`: detiene la API y el worker, hace un respaldo verificado y toma una huella de la base. Corre la suite con el VPD activo, restaura el respaldo, exige la misma huella y vuelve a levantar todo (unos 15 minutos sin servicio) |
| Sondeo de entradas | `SONDEO=SI` en el mismo ciclo: cada petición de la suite se repite cambiando un solo dato por uno inválido (letras en fechas y montos, fechas imposibles, números enormes, listas por texto, 5000 caracteres, caracteres de control, ids basura en la ruta y la consulta). Toda respuesta 500 y todo cambio aceptado con un dato inválido queda en `api/var/sondeo-entradas.jsonl`. Las fallas de la suite en este modo son esperables (el sondeo cambia el estado); la regresión se mide con el ciclo normal |
| Pruebas del backend | `bash herramientas/pruebas.sh` (Oracle real, en un contenedor aparte) |
| Una parte | `bash herramientas/pruebas.sh --filter ActivosTest` |
| Pruebas del frontend | `cd frontend && bash test-support/run.sh` |
| Análisis de PHP | PHPStan, en el CI de GitHub |
| Pruebas funcionales | En producción, con las cuentas de prueba por rol (`docs/PRUEBAS_POR_ROL.md`). Hay un solo entorno: no se levanta QA ni otra copia |

**Qué hace `desplegar.sh`:**
1. Respaldo verificado; si falla, se detiene.
2. Construye las imágenes de la API y del frontend.
3. Corre `migrador`; si el esquema no queda completo, se detiene sin arrancar la API.
4. Arranca todo y espera a que esté sano.
5. Hace una prueba de humo.

**Migraciones:** son irreversibles en la práctica: `Version20261106000000` (unir Disponible en En Bodega) no tiene marcha atrás. Para volver atrás, se restaura el respaldo del despliegue.

### Pruebas que existen

| Nivel | Dónde | Cuenta |
|---|---|---|
| Backend, unitarias e integración | `backend/api/tests/` | 108 unitarias y más de 210 de integración sobre la base de producción, con respaldo y vuelta exacta (`herramientas/pruebas_produccion.sh`) |
| Frontend | `frontend/src/**/*.test.*` | 42 |
| Navegador | `backend/herramientas/qa/e2e` | Playwright en Chromium, Firefox, WebKit y móvil, en la misma ventana sobre producción (`herramientas/qa/e2e.sh`) |
| Funcionales | `docs/PRUEBAS_POR_ROL.md` | En producción, por rol |
| Resistencia | `backend/herramientas/resistencia.sh` | Concurrencia y durabilidad |

### Diagnóstico rápido

| Síntoma | Revise |
|---|---|
| La página no abre | `desplegar.sh estado`; `docker logs inventario-caddy-1` |
| Abre pero no carga datos | `docker logs inventario-api_php-1 --tail 100` y busque el `request_id` que muestra el error |
| 503 o error de Oracle | `docker logs inventario-oracle-1 --tail 100` |
| No salen correos | `SMTP_HOST`; `docker logs inventario-worker_php-1` y `SYS_EMAIL_OUTBOX` |
| Un adjunto no abre | `docker logs inventario-minio-1`; `mc du` |
| Una persona no ve un activo | Sedes de su usuario (VPD) antes que el rol |
| Alerta de respaldo | `docker logs inventario-backup_db-1`, `BACKUP_DIR/oracle/*.log` |
| Tras cambiar de red | La dirección nueva debe estar en `DOMAIN` y `BACKEND_CORS_ORIGINS` |

## Capas y sus dependencias

| Capa | Carpetas | Puede depender de |
|---|---|---|
| Entrega | `Controller`, `Http`, `EventListener` | Negocio y dominio. Nunca consulta la base |
| Negocio | El resto de `src/` (casos de uso) | Dominio y los puertos (interfaces) que ella misma define. No conoce HTTP ni SQL |
| Datos | `Repositorio`, `<módulo>/Infrastructure`, `Db`, `Esquema` | Implementa los puertos del negocio. Aquí vive todo el SQL de Oracle |
| Dominio | `Dominio`, `<módulo>/Domain` | Nada externo: valores y reglas sin framework |

- **Errores:** el negocio lanza `ErrorDominio` con un motivo (`MotivoError`: no encontrado, conflicto, inválido…) y el código estable que traduce el frontend. Solo `ErroresListener::estadoHttp` convierte el motivo en estado HTTP.
- **Datos:** cada módulo define su puerto en `<Módulo>/Puertos` (por ejemplo `Inventario/Puertos/Proveedores`) y la capa de datos lo implementa (`Repositorio/ProveedoresOracle`). Symfony enlaza la interfaz con su única implementación.
- **Vigilancia:** `tests/Unit/ArchitectureTest.php` lee las importaciones de todo `src/` y falla si un archivo nuevo mezcla capas. Los archivos que aún las mezclan están en `tests/Unit/architecture-baseline.php`; esa lista solo puede reducirse. Tras migrar un módulo: `php tests/Unit/architecture-baseline.php --write`.
- **Estado al 2026-11-14:** errores HTTP fuera del negocio en todo el sistema y ninguna clase de negocio ni de entrega con SQL propio (eran 62 y 15). Tres formas de sacar el SQL: las clases que mezclaban reglas y consultas usan un puerto o un almacén de la capa de datos (`Repositorio/*`, `<Módulo>/Infrastructure/*Store`, `ConsultasComunes`, `ConsultasDocumentos`); las que eran solo persistencia o consultas de lectura (kardex, reportes, sugerencias, secuencias, colas) se reubicaron enteras en `<Módulo>/Infrastructure`; y quien solo abría transacciones usa `Db/Transaccion`, que además traduce los choques de restricciones a errores de dominio (`ejecutarUnica`, `sinViolaciones`). `Db/DiagnosticoBd` clasifica las excepciones del motor para el oyente de errores. El acceso a la cuenta es un caso de uso (`Autenticacion/AccesoCuenta`, `CierreDeSesion`, `AutoservicioContrasena`, `IntentosFallidos`) que no conoce HTTP: devuelve la sesión abierta o el desafío, y `Http/CookiesSesion` es el único lugar que escribe las cookies. Las clases grandes del inventario están partidas por caso de uso: `Activos` (lectura, alta, edición), `BajaDeActivos`, `ComponentesDeActivo`, `EspecificacionesDeActivo`; `Software`, `Licencias`, `InstalacionesDeSoftware`; `Movimientos` (asignación, devolución, transferencia), `TiposMovimiento`, `SalidaDePersona`, `InstalacionEnArea` y `ReglasCustodia` (comprobaciones comunes). La validación de entradas es un módulo propio que no conoce HTTP (`Validacion/Entrada`, `Validacion/ErrorValidacion`); `Http/Peticion` la construye desde la petición y lee los archivos subidos. Quien audita recibe el origen de la operación (`Dominio/Origen`), no la petición. Los controladores de catálogos y de organización delegan sus reglas en `Catalogo/EspecificacionesPorTipo`, `Catalogo/KitsEstandar`, `Catalogo/CatalogoTecnico`, `Organizacion/Departamentos`, `Organizacion/Personas` y `Organizacion/ConfiguracionGlobal`. Las cuatro reglas de capas (`tests/Soporte/Capas.php`) se cumplen sin excepciones.
