# Traspaso a un equipo Linux

Corte del 2026-12-14. Esta guía basta para clonar el proyecto en un equipo Linux con más recursos y seguir trabajando
como en el equipo Windows donde se hizo hasta ahora: qué es el sistema, cómo está armado, qué hace falta instalar
(incluido graphify), cómo se prueba, qué reglas de trabajo siguen vigentes y qué queda pendiente. Al final está el
**prompt** para empezar la siguiente sesión de Claude Code.

## 1. Qué es y dónde está

Inventario de equipos de TI para varias sedes y países: ingreso a bodega (Compras registra, TI clasifica), custodia y
movimientos, mantenimiento, licencias y software, consumibles, red y extensiones, tomas físicas, cierre mensual,
valor contable y traslados entre países, todo con trazabilidad por kardex encadenado. Interfaz en español, inglés e
italiano.

| Pieza | Tecnología |
|---|---|
| API (`backend/api`) | PHP 8.5, Symfony 8.1, FrankenPHP, Doctrine DBAL con OCI8 (sin ORM) |
| Base de datos | **Oracle Database 21c XE, y solo Oracle** (VPD, ROW ARCHIVAL, disparadores, Data Pump) |
| Frontend (`frontend`) | React 19, MUI 7, TypeScript, Vite, notistack, i18next |
| Servicios | Caddy, Nginx, Redis, MinIO, Mercure, worker de Symfony Scheduler/Messenger |
| Pruebas | PHPUnit (unitarias e integración contra Oracle real), PHPStan nivel 8, Vitest, ESLint, Playwright |
| Despliegue | Docker Compose; `backend/herramientas/desplegar.sh` |

- Repositorio: `https://github.com/J4GS10/SW-INV-TI-PHP`, rama `main`. Las versiones anteriores (Python/Oracle y PostgreSQL) son otros repositorios y no se usan.
- **Producción** corre hoy en el equipo Windows original con Docker Desktop (proyecto compose `inventario`, `https://<IP de Wi-Fi del equipo>`). Es el **único entorno**: no hay QA. El equipo Linux es para **desarrollar y probar**, no para producción, salvo que se decida migrarla (ver la sección 8).

## 2. Lo que hay en el repositorio

```
README.md                     comandos de despliegue y pruebas
docs/ARQUITECTURA.md          diseño completo: piezas, seguridad, modelo de datos, flujos, cómo leer el código  ← leer primero
docs/ESTADO.md                bitácora del trabajo hecho, por fecha
docs/FASE_D.md                fase en curso (unir duplicados, cambio de país, calidad de datos)
docs/PRUEBAS_POR_ROL.md       cuentas de prueba y qué debe ver cada rol
docs/PUESTA_EN_MARCHA.md      instalar en un servidor nuevo
docs/INSTALACION_CLIENTE.md, PUBLICAR_VERSION.md, VERSIONES.md, MANUAL_OPERACION.md, DNS_ACTIVE_DIRECTORY.md, GLOSARIO.md
backend/api/src               código de la API (ver «Diseño» abajo)
backend/api/migrations        migraciones de Doctrine con SQL explícito (una por cambio de esquema)
backend/api/tests             Unit/ (sin base) e Integracion/ (Oracle real)
backend/deploy                docker-compose.yml, Caddyfile, .env.example (los .env reales NO se versionan)
backend/docker                Dockerfile de la API (etapas dev, prod)
backend/herramientas          desplegar, pruebas, verificar, instalación, respaldos, ventana de producción
backend/herramientas/qa       suite de navegador (e2e.sh, aislado.sh, e2e/ con Playwright), carga, siembra
frontend/src                  features/<módulo>, components/, hooks/, locales/{es,en,it}.json
img-errores/                  capturas de defectos reportados (lista-metodos.png: etiquetas sin traducir en
                              «Métodos de activación»; parece corregido, ver pendientes)
```

No se versionan (`.gitignore`): `backend/deploy/.env`, `.env.php` y demás secretos, `backend/api/var/` (evidencias,
instalación aislada), `vendor/`, `node_modules/`, `dist/` y `graphify-out/` (se regenera).

## 3. Arquitectura e infraestructura

El detalle está en [arquitectura](ARQUITECTURA.md). En resumen:

```
Navegador ─HTTPS 443─► Caddy ─ /api, /health, /.well-known/mercure ─► API (FrankenPHP + Symfony) ─► Oracle 21c
                           └─ todo lo demás ─► Nginx (React compilado)        │                 ├► Redis
                                                                               └► MinIO (adjuntos)
Worker PHP (scheduler): correos, avisos, purgas, AD, cierre de tomas grandes, resumen semanal
Migrador (una vez por despliegue, como dueño del esquema) · backup_db (Data Pump cada hora) · backup_minio · backup_replica
```

- **Redes Docker:** `internal` sin salida a Internet (Oracle, Redis, MinIO, migrador, respaldos); `salida` (Caddy,
  Nginx); la API y el worker están en las dos. Solo Caddy publica puertos (80 y 443).
- **Usuarios de Oracle:** `INVENTARIO` (dueño, solo migrador y respaldos), `INVENTARIO_APP` (API y worker: solo DML)
  e `INVENTARIO_LECTURA` (solo SELECT, vistas `LEC_*` sin secretos).
- **Seguridad en la base** (`backend/api/src/Esquema`, la instala el migrador de forma idempotente): VPD por sede
  (`INV_CTX.fijar_usuario`), borrado lógico con `ROW ARCHIVAL`, `ROW_VERSION` con disparadores `TRG_RV_*`
  (concurrencia optimista, `If-Match`), kardex con sello encadenado e inmutable, disparadores que impiden corregir
  lo contable (`FIN_ASSET_TRANSFER`).
- **Sesión Oracle** (`App\Db\SesionOracleMiddleware`): fija NLS y `"_b_tree_bitmap_plans" = FALSE`. Oracle 21c
  devolvía filas equivocadas en consultas `columna <> :bind` con planes BITMAP AND (rechazaba ediciones como si
  fueran duplicados); el ajuste lo evita en toda la aplicación.
- **API:** JWT con 2FA TOTP, roles con `#[Autenticado(roles: …)]`, alcance por sede, `Idempotency-Key`, `If-Match`
  con `#[Versioned]`, límites por minuto (Redis), avisos en vivo por Mercure, quitar costos de las respuestas a los
  roles `Roles::SIN_COSTOS` (`OcultarCostosListener`).
- **Producción hoy:** Windows con Docker Desktop, proyecto `inventario`. Secretos en `backend/deploy/.env` y
  `.env.php` de ese equipo (claves de Oracle, JWT, Fernet, MinIO, Redis, SMTP/AD apagados). Respaldos Data Pump
  verificados en `backend/deploy/backup`. Cuenta inicial `sa`; cuentas de prueba por rol `qa_*` (ver
  [pruebas por rol](PRUEBAS_POR_ROL.md)).

## 4. Diseño del código

- **Capas** (lo vigila `tests/Unit/architecture-baseline.php`, que `verificar.sh` corre):
  - `Controller/` y `Http/`: entrada HTTP, validación (`Peticion`, `Campo`, `Entrada`), roles y respuesta. Sin SQL.
  - Servicios de negocio (`Inventario/`, `Catalogo/`, `Organizacion/`, `Accounting/Application`, `Network/`…): reglas y
    transacciones (`Transaccion::ejecutar`). Sin HTTP ni SQL; lanzan `ErrorDominio` con un código.
  - `*/Domain`: reglas puras, sin dependencias.
  - `*/Infrastructure/*Store.php`: el SQL (DBAL), y nada de reglas.
- **Errores:** un código en inglés (`STATE_ALREADY_EXISTS`) que la interfaz traduce en `frontend/src/locales/{es,en,it}.json` (`errors.*`). Todo código nuevo lleva sus tres textos.
- **Idiomas:** código, esquema y API en inglés desde 2026-11-02 (lo anterior sigue en español; no se renombra sin motivo); documentos y commits en español; la aplicación en es/en/it.
- **Esquema:** solo por migración nueva en `backend/api/migrations` (SQL explícito, `isTransactional(): false` para DDL), más las consultas afectadas en el mismo cambio. Una tabla nueva con `ROW_VERSION` va en `App\Db\RowVersions::TABLES` y en la constante `VERSIONADAS` de su migración (lo exige `RowVersionTest`).
- **Interfaz:** cada rol ve solo lo que trabaja: sin menús, botones apagados ni avisos de permiso para lo que no puede hacer (`usePermissions`). Quien no ve costos tampoco los registra.

## 5. Preparar el equipo Linux

Pensado para Ubuntu 24.04 o Debian 12; cualquier distribución con Docker sirve.

**Hardware:** 16 GB de RAM como mínimo, 32 GB recomendado. La suite de navegador completa con Oracle, la API, el
worker y Playwright superó la memoria del equipo Windows (32 GB compartidos con Docker Desktop).

```bash
# 1. Paquetes base
sudo apt update && sudo apt install -y git curl ca-certificates bash jq unzip python3 python3-venv pipx
# 2. Docker Engine + Compose (repositorio oficial de Docker)
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker "$USER"     # cerrar sesión y volver a entrar
docker compose version              # debe ser v2
# 3. Node 24 (para Claude Code y herramientas locales; las pruebas del frontend corren en contenedor)
curl -fsSL https://deb.nodesource.com/setup_24.x | sudo -E bash - && sudo apt install -y nodejs
# 4. Claude Code
npm install -g @anthropic-ai/claude-code
# 5. El código
git clone https://github.com/J4GS10/SW-INV-TI-PHP.git ~/SW-INV-TI-PHP
cd ~/SW-INV-TI-PHP && git config user.name "J4GS10"
```

Las imágenes (PHP de desarrollo, Oracle XE, Playwright, node:24-alpine) se descargan la primera vez.

### graphify (grafo de conocimiento del código)

En Windows corría en Docker porque no había Python; en Linux se instala nativo:

```bash
pipx install "graphifyy[sql]==0.9.108"   # la versión fijada que se usaba; [sql] agrega las migraciones .sql al grafo
graphify --help                          # comprobar; si ofrece «install», instalar con él la skill de Claude Code
cd ~/SW-INV-TI-PHP && graphify update .  # genera graphify-out/ (solo análisis del código, sin LLM ni red)
graphify explain "PersonMerge"           # consultas: explain, path "A" "B", query "..."
```

Si la skill `/graphify` de Claude Code no queda instalada con el paso anterior, se instala como indique la
documentación del paquete `graphifyy` (en Windows quedó en `~/.claude/skills/graphify`). Tras cambios grandes:
`graphify update .`.

### Claude Code

- Plugin **ECC** (`ecc`), que se usó para revisiones (`/ecc:security-review`, `/ecc:e2e-testing`,
  `/ecc:verification-loop`, agentes de revisión). Su gancho GateGuard pide datos antes de crear archivos o correr
  comandos: se contestan y se reintenta.
- Skill **graphify** (arriba).
- Las reglas de trabajo de la sección 7: el prompt de la sección 9 pide guardarlas en la memoria del proyecto.

## 6. Cómo se trabaja y se prueba

Desde `backend/` (todo corre en contenedores; nada toca producción salvo lo marcado):

| Comando | Qué hace | Tiempo |
|---|---|---|
| `bash herramientas/verificar.sh` | Capas, PHPStan 8, unitarias (267) y contenedor de servicios. Sin base ni red | 1–3 min |
| `bash herramientas/pruebas.sh --filter '(Catalogos\|Ubicacion)Test::'` | Integración contra Oracle real desechable, por grupos | 2–10 min |
| `bash herramientas/pruebas.sh` | Suite completa de integración (≈ 310 pruebas). Con más RAM puede ir de una vez | 30–60 min |
| `AISLADO=SI MANTENER=SI bash herramientas/qa/e2e.sh --project=api --project=recorrido --project=usuario --workers=1` | Navegador contra una instalación **aislada** nueva (`inventario-aislado`), sin tocar producción. `MANTENER=SI` la deja en pie para repetir | 12 min |
| `AISLADO=SI MANTENER=SI bash herramientas/qa/e2e.sh --project=chromium` | Pantallas (`pruebas/ui`). También `firefox`, `webkit`, `movil-android`, `movil-iphone` | variable |
| `bash herramientas/qa/sql_aislado.sh "SELECT …;"` | SQL en la instalación aislada (`COMO=APP` para pasar por VPD) | — |
| `node herramientas/qa/e2e/cobertura_rutas.mjs api/var/qa/evidencia/e2e/registros/rutas.json api/var/qa/evidencia/e2e/registros/api_*.log` | Qué rutas de la API ejercitó la suite de navegador | — |
| `cd ../frontend && bash test-support/run.sh` | tsc, ESLint y Vitest (183) | 2–4 min |
| `CONFIRMAR=SI bash herramientas/pruebas_produccion.sh`, `CONFIRMAR=SI bash herramientas/qa/e2e.sh` | **Contra producción**: la detienen, respaldan y restauran. Solo en el equipo de producción y con permiso | — |

Evidencia de la suite de navegador: `backend/api/var/qa/evidencia/e2e/` (capturas, `error-context.md`, trazas,
`registros/`). Para leer una traza: `unzip trace.zip -d /tmp/traza` y ver `*.network` y `resources/`.

Desde el 2026-12-14, cada corrida aislada empieza con la base vacía: borra la instalación que haya quedado antes de
levantarla. Antes los datos se acumulaban (más de 500 activos en la sede de prueba) y daban fallas falsas.
`MANTENER=SI` la deja en pie al terminar, para revisarla. `REUSAR=SI` la reutiliza tal como quedó, para repetir rápido
una prueba mientras se depura; con ella vuelven los datos acumulados, y por eso las pruebas siguen buscando lo suyo por
nombre.

**Probar como en producción (copia real, 2026-12-15).** La instalación aislada usa la misma imagen y el mismo
`docker-compose.yml` que producción; con estas dos variables también sus datos:

```bash
RESPALDO=~/Descargas/inventario_AAAAMMDD_HHMMSS.dmp CLAVES_PRODUCCION=~/Descargas/claves_produccion.env \
  AISLADO=SI MANTENER=SI bash herramientas/qa/e2e.sh --project=api --project=recorrido --project=usuario --workers=1
```

- `RESPALDO`: un respaldo de producción (`BACKUP_DIR/oracle` del equipo Windows). Se restaura con `impdp` en la base
  aislada y después corren las migraciones nuevas, así se prueban sobre los datos reales (la de bodega incluida).
- `CLAVES_PRODUCCION`: un archivo con las líneas `FIELD_ENCRYPTION_KEY=` y `HMAC_KEYS=` del `.env` de producción. Sin
  ellas los datos cifrados de la copia (DPI, credenciales, 2FA) no se leen. Va solo al `.env` aislado, que no se versiona;
  al terminar, borrar el respaldo y el archivo de claves de `~/Descargas`.
- Lo único simulado: directorio activo y correo (dobles de prueba).
- No trae los adjuntos de MinIO (no están en el respaldo de la base): los archivos adjuntos de la copia no se descargan.
- Para copiar un respaldo hecho en la instalación aislada: `docker exec inventario-aislado-oracle-1 cat
  /opt/oracle/respaldos/<archivo>.dmp > destino` (el archivo es del usuario de Oracle del contenedor).
- Probado el 2026-12-15 con un respaldo de la propia instalación aislada: restauración sin errores, migraciones aplicadas y
  `compartidos.spec.ts` en verde.

## 7. Reglas de trabajo vigentes

Son decisiones del dueño del proyecto; siguen valiendo en Linux.

1. **Solo Oracle 21c** y **solo herramientas gratuitas**. Nada de PostgreSQL ni servicios de pago.
2. Docs, commits y conversación **en español**; código nuevo, esquema y API en inglés; app en es/en/it.
3. **Git:** commits como `J4GS10`, **sin líneas de coautor**. El push lo hace el dueño o se pide permiso.
4. **Pruebas al final:** comprobaciones estáticas por tanda de cambios; la suite masiva una vez, cuando todo esté listo. No repetir suites grandes sin necesidad.
5. **Producción es el único entorno.** Nada de levantar QA permanentes; lo desechable se borra al terminar. `persistencia.sh` nunca contra producción. Lo que detiene producción (`CONFIRMAR=SI …`) se pregunta antes. Desplegar se pregunta antes.
6. **Red (equipo de la empresa):** con el cable de red conectado no se despliega, ni se descarga, ni se hace push, ni se toca nada de la LAN; nunca se usa la CA corporativa (Fortinet). Solo Wi-Fi sin cable. En el equipo Linux, si está en la red corporativa, aplica igual.
7. **Cada rol ve solo lo que trabaja.** Quien no ve costos tampoco los registra.
8. **DPI/DNI:** completo solo para ADMIN_TI, cada consulta auditada, el número nunca en la auditoría.
9. Decisiones de la fase D ya tomadas (no volver a preguntarlas): están en [fase D](FASE_D.md), «Decisiones del 2026-12-10».
10. No restaurar documentos que el dueño borró a propósito: `docs/PENDIENTES.md`, `docs/PLAN_MEJORAS.md`, `docs/PROMPT_SIGUIENTE_CHAT.md` ni el `CLAUDE.md` del repositorio.

## 8. Pendientes

Validación del 2026-12-14 (todo en la instalación aislada, sin tocar producción):

| Comprobación | Resultado |
|---|---|
| Unitarias del backend, PHPStan 8, capas, contenedor | 267 en verde, sin errores |
| Frontend (tsc, ESLint, Vitest) | 177 en verde |
| Integración: Ubicación, Red, Trazabilidad, Catálogos | En verde tras los cambios |
| Navegador, tanda 1 (`api`, `recorrido`, `usuario`) | **82 en verde, 0 fallas**, 3 omitidas (límites, ver abajo). 260 de 422 rutas ejercitadas |
| Navegador, tanda 2 (`chromium`, `firefox`, `webkit`, `movil-android`, `movil-iphone`), en Linux el 2026-12-14 | **133 en verde** tras las correcciones de abajo |
| Límites de peticiones con los valores de producción (`limites.spec.ts`), en la instalación aislada | **4 en verde** |
| Cobertura (2026-12-14): reportes, contabilidad y documentos como usuario común (`usuario/reportes.spec.ts`), lote en paralelo con Chromium | **64 en verde** (3 workers); **293 de 422 rutas** ejercitadas (antes 281) |
| Integración completa (`pruebas.sh`), 2026-12-14, con bodega por sede | **562 pruebas**: 2 fallas, ambas de pruebas que esperaban la regla vieja; corregidas y en verde (`ActivosTest`, `ArchivosTest`, `BodegasTest`: 23) |
| Navegador con base limpia (2026-12-14, tras todas las mejoras) | Tanda 1: **85 en verde**, 2 fallas corregidas y repetidas en verde (13). Tanda 2: **133 en verde**, 0 fallas. **297 de 422 rutas** ejercitadas |

Lo que resta, en orden:

1. ~~**Suite de navegador, tanda 2**~~ **Hecho el 2026-12-14 en Linux** (ver «Tanda 2» abajo).
2. ~~**Pruebas de límites**~~ **Hecho el 2026-12-14:** `AISLADO=SI QA_LIMITES=produccion bash herramientas/qa/e2e.sh --project=api pruebas/api/limites.spec.ts` (6 min). La prueba esperaba el diseño anterior al 2026-12-09 (5 intentos por IP); ahora comprueba el vigente: 5 por cuenta e IP sin bloquear a otra cuenta de la misma IP, 30 por IP al rociar contraseñas y 100 por usuario en la API, también en ráfagas concurrentes. 4 en verde, con los límites exactos (5/40, 30/60 y 100/160 atendidas).
3. ~~**Cobertura de rutas**~~ **Hecho el 2026-12-14** (ver «Cobertura como usuario común» abajo). Quedan 129 rutas sin una respuesta correcta en la suite de navegador; ninguna de la prioridad (reportes, contabilidad, exportes, documentos). `GET /export/auditoria.csv`, que ninguna pantalla usaba, se retiró el 2026-12-14 (queda `/gov/auditoria.csv`).
4. ~~**Suite de integración completa**~~ **Hecho el 2026-12-14** (ver la tabla). Mejoras del 2026-12-14 hechas antes de correrla, a pedido del usuario:
   - Recarga en vivo filtrada: cada pantalla declara qué cambios le importan (`hooks/liveResources.ts`), y las consultas por POST marcadas `#[SoloLectura]` ya no se anuncian.
   - Ninguna respuesta vieja reemplaza a la más reciente (`useLatestRequest`). Una prueba lo exige en toda pantalla con recarga en vivo.
   - Búsqueda de personas en el servidor (`GET /org/personas/buscar`) al unir personas, entregar equipos o puestos, dar salida a consumibles y elegir el responsable de un área.
   - Montos de los PDF con el formato del idioma (`FormatoLocal::montoLegible`).
   - Una carga que seguía en curso ya no deshace lo que la persona acaba de guardar: al cerrar el mes recién elegida la sede, la pantalla volvía a mostrarlo abierto (defecto real, hallado por `reportes.spec.ts`). Corregido también al reabrir, al cerrar una toma, en componentes y en alta disponibilidad; `liveRefreshGuard.test.ts` lo exige.
   - Cada corrida aislada empieza con la base vacía (`REUSAR=SI` reutiliza la que quedó).
   - **Bodega por sede**: ningún equipo queda sin área y el de uso general exige responsable (ver [arquitectura](ARQUITECTURA.md#dónde-está-cada-equipo-bodega-persona-o-área)). Migración `Version20261221000000`; prueba `BodegasTest`. Las áreas no tienen jefe registrado, así que el responsable se elige a mano.
5. **Desplegar** en producción lo de este corte (pedir permiso): trae las migraciones `Version20261219000000` (personas: historial laboral y documento por país), `Version20261219100000` (`FIN_ASSET_TRANSFER`, precio acordado) y `Version20261220000000` (`ROW_VERSION` en tipos de movimiento), `Version20261221000000` (equipos sin área a la bodega de su sede), `Version20261222000000` (renovación de sesión repetible), `Version20261223000000` (`CAT_DISTINCT_PAIR`, pares marcados como distintos) y `Version20261224000000` (vacía las respuestas de reintento guardadas en claro). Se hace en el equipo de producción con Wi-Fi y sin cable (`bash herramientas/desplegar.sh`).
6. ~~**Fase D, bloque 4**~~ **Hecho el 2026-12-15, sin desplegar:** pantalla «Calidad de datos» por responsable, «Son distintos» con su lista de apartados y apartado en el resumen semanal. Pruebas: `DataQualityTest`, `DataQualityPage.test.tsx` y `usuario/calidad.spec.ts`.
7. **GitHub Actions:** confirmar que el flujo del backend pasa con `APP_ENV=test` en `composer install`.
8. Revisiones menores encontradas en las pruebas:
   - Ubicaciones repetidas ya existentes en producción: la regla nueva (mismo nombre bajo el mismo padre) solo impide las nuevas; revisar si hay y unirlas.
   - ~~Consumibles: la unidad sale en singular con cantidades («6 unidad»).~~ Corregido el 2026-12-14: `quantityWithUnit` pone en plural y traduce las unidades del sistema («6 unidades», «6 boxes»); las que agrega un usuario se muestran tal cual.
   - ~~`sembrar.php` crea personas de prueba con el usuario como apellido (con «_»)~~. Corregido el 2026-12-14: el apellido sale del usuario, solo con letras (`qa_admin_ti_norte` → `AdminTiNorte`).
   - ~~Captura `img-errores/lista-metodos.png`~~: seguía sin corregir. Los 14 campos de «Métodos de activación» (`MAC_Pide_*`, `MAC_Etiqueta_*`) no tenían traducción: los interruptores decían todos «Pide detalle escrito» y los campos mostraban la clave interna. Corregido el 2026-12-14, con una prueba que exige las etiquetas en los tres idiomas (`extrasLabels.test.ts`).
   - `TrazabilidadTest` dio 401 intermitentes en el pasado (sospecha: reloj de WSL y el `iat` del JWT). En Linux no se repitió: suite de integración completa del 2026-12-14 (562 pruebas) sin ningún 401.
9. **Equipo Windows:** al terminar, borrar la instalación aislada (`docker compose -p inventario-aislado down -v`, imágenes `inventario-php:e2e` e `inventario-frontend:e2e`, carpeta `backend/api/var/qa/aislado`).

### Tanda 2 en Linux (2026-12-14)

- **Defecto real, inicio de sesión:** al cargar la página, la sesión se comprueba preguntando a las otras pestañas (hasta 300 ms). Si la persona entraba antes de que terminara (un gestor de contraseñas que envía solo, un equipo lento), el «sin sesión» tardío borraba el login y volvía a `/login`. Ahora `AuthContext` lleva una generación de la sesión: un inicio o cierre explícito invalida las comprobaciones y renovaciones que empezaron antes (tampoco una renovación lenta reabre una sesión cerrada). Pruebas: `context/AuthContext.test.tsx` (fallan sin el arreglo).
- **`e2e.sh` en Linux:** Docker Engine aplica los permisos de lo montado (Docker Desktop no): Playwright corría como `pwuser` (1001) y no podía leer la siembra (carpeta 0700) ni escribir la evidencia. Ahora, fuera de Git Bash, corre con el uid del equipo y copia las pruebas a `/tmp/e2e`.
- **Pruebas corregidas:** Compras entra al Centro de catálogos desde la fase A (solo sus orígenes del ingreso; la prueba ahora lo comprueba); avisos esperaba la URL en vez de la marca de leído; navegación tomaba la instantánea y buscaba errores en la pantalla anterior (`networkidle` no espera nada en una SPA: ahora espera las migas de la pantalla); `login.spec` abría dos sesiones TOTP de `qa_superadmin` sin necesidad.
- Con varios navegadores a la vez, las pruebas que entran como `qa_superadmin` hacen fila por su TOTP (un paso de 30 s por inicio): para repetir solo `login.spec` y `navegacion.spec` en los cinco, usar `--workers=1`.

### Cobertura como usuario común (2026-12-14)

Nueva `pruebas/usuario/reportes.spec.ts`: cada trabajo con clics y con el rol que lo hace, comprobando pantalla, archivo y Oracle.
Compras crea, corrige y desactiva una categoría contable; el técnico cuenta una toma por área, anota y marca como localizado un
faltante (no ve «Baja» ni «Descargar reporte»); TI pide la baja del otro faltante (queda pendiente de otro administrador) y descarga
el reporte CSV de la toma; el técnico saca una sola acta (PDF) de dos entregas; TI cierra el mes anterior (la importación se bloquea),
baja el Excel y lo reabre con motivo (queda en el historial); solo TI ve completo un DPI (`no-store`, auditado sin el número) y el
auditor lo encuentra en Auditoría y lo exporta (el CSV tampoco lleva el número). `usuario/personas.spec.ts` revisa además el PDF del
informe de traslado. Cuenta nueva en la siembra: `qa_reportes_ti` (TOTP propio). El cierre de mes y las dos pruebas de importación se
turnan con el cerrojo `sinMesCerrado` (`soporte.ts`): un mes cerrado bloquea la importación en todas las sedes.

Defectos reales corregidos, cada uno con su prueba:

- **Reporte CSV de la toma:** la columna «Área» traía el número interno del área. Ahora lleva su ruta legible
  (Edificio › Piso › Área) en el idioma pedido (`ReportesCsv::toma`, `ArchivosTest::testLicenciasYReporteDeTomaEnCsv`).
- **Tablas (`DataTableShell`):** cada recarga cambiaba las filas por el esqueleto de carga, así que una actualización en vivo cerraba
  el menú o el diálogo que la persona tenía abierto sobre una fila. Ahora el esqueleto es solo para la primera carga; al recargar se
  conservan las filas con una barra fina y `aria-busy` (`DataTableShell.test.tsx`).
- **Empleados, Departamentos y Usuarios se vaciaban en horas de trabajo:** se recargaban con *cualquier* cambio del sistema y sus
  listas tienen un límite propio (20, 10 y 30 por minuto): con actividad, 429 y la lista vacía. Ahora solo recargan con lo que las
  cambia (`org`, `trazabilidad`, `aprobaciones`, `me/`).
- **Respuestas tardías que pisaban a las nuevas** en Consumibles, Proveedores, Trazabilidad (custodia, resumen, motivos, kardex),
  kits y elementos de catálogo y credenciales de software: se guardaba la respuesta antes de comprobar que fuera la última pedida;
  con otro filtro o una recarga de por medio, quedaban datos viejos o de otros filtros (`ConsumablesPage.test.tsx`).

Pruebas corregidas (no eran defectos): el alta no ubica un equipo (se ubica al entregarlo); el reporte de la toma lista solo las
excepciones; el acta identifica los equipos por host y serie (formato de la empresa); cerrar el mes responde 201; Chromium entrega a
Playwright el cuerpo de un CSV ya decodificado, sin BOM (se comprueba el archivo descargado); la lista de categorías y la de
consumibles paginan y la base aislada acumula datos de otras corridas (la prueba busca o desactiva lo suyo).

### Revisión con ECC (2026-12-15)

Revisión de lógica (`ecc:php-reviewer`), seguridad (`ecc:security-reviewer`) y uso (`ecc:react-reviewer`), con
énfasis en el usuario común. Corregido, con sus pruebas (`BodegasTest` 7, `ImportacionTest`, `SaludTest`, consumibles,
`liveRefreshGuard.test.ts`):

- Cambio de sede a la bodega de la sede nueva; componentes que siguen a su equipo; la toma solo reubica lo que está
  en bodega y dice qué no movió; la importación solo acepta bodegas; la salida de una persona se detiene si es
  responsable de equipos de uso general; la edición en lote no vacía el área ni mueve lo de baja.
- Meses cerrados: la baja no se fecha en un mes cerrado ni en el futuro, y la fecha de compra no entra ni sale de uno
  (`MesesCerrados`). Un alta nueva con fecha de un mes cerrado sí se acepta: es inventario histórico que entra tarde.
- Toda salida de consumible va a una persona activa, a un equipo o lleva motivo.
- Seguridad: la auditoría de un activo no guarda montos; la búsqueda de personas no devuelve documento ni datos del
  directorio y buscar inactivas es de administración; un área de otra sede responde como inexistente; `/metrics` y
  `/health/full` no responden a lo que llega por el proxy.
- Pantallas: fechas en hora local (después de las 18:00 la compra salía «futura»); la edición en lote no borra datos
  con campos vacíos; asignar con hostname vacío no lo borra; el cierre de un ticket y el del mes no se envían dos veces;
  el año del cierre se elige de una lista; las cargas que fallan lo dicen (salida de persona, devoluciones, áreas).

**Datos de muestra** (2026-12-15), para probar sin la copia de producción:
`AISLADO=SI MANTENER=SI bash herramientas/qa/e2e.sh --project=muestra` deja la instalación aislada con una empresa
ordenada, creada por la API con su kardex y su auditoría (`pruebas/muestra/muestra.spec.ts`, cuenta `qa_muestra_ti`).
No repite los datos si ya están (`REUSAR=SI`).
El respaldo hecho a partir de ellos y sus claves quedan en `backend/api/var/qa/muestra/` (no versionado) y se restauran con
`RESPALDO=` y `CLAVES_PRODUCCION=` como una copia de producción. Contiene:

- Guatemala · Oficinas Centrales y Lima · Oficina Comercial, con sus áreas.
- Cinco departamentos, cinco cargos, cinco personas, cinco proveedores (NIT válidos y un RUC de Perú) y cinco consumibles
  con costo.
- Cinco equipos con categoría contable de cómputo (se deprecian):
  - tres laptops asignadas;
  - una impresora instalada en Contabilidad con responsable;
  - un monitor regalado a Lima (sin cargo).
- La laptop de quien cambió de país a Lima, cobrada a su valor neto (Q2 624.91 de Q10 500).
- Una reparación cerrada con su costo y una salida de tóner.
- Un proveedor escrito dos veces, para unirlo en «Calidad de datos».

**Auditoría de producción (2026-12-15, guías de ECC).** Corregido, con sus pruebas:

- **Secretos en las respuestas de reintento:** `SYS_IDEMPOTENCY_KEY` guardaba 24 horas, en claro, la respuesta de cada escritura: también
  el secreto y los códigos de recuperación del 2FA. Pasaban a los respaldos y los leía la cuenta de consulta. Ahora se cifran
  (`Http/Idempotencia`). Tras desplegar, quien activó el 2FA desde que existe esa tabla debería regenerarlo.
- **Código de operador y equipos de confianza:** el cambio y su auditoría iban en dos commits; ahora van en uno.
- **Asignar y mantenimiento:** una sugerencia que llegaba tarde reemplazaba el área o la persona a medio escribir.
- El CI revisa vulnerabilidades (`composer audit`, `npm audit` en alto o crítico).

**Estado del sistema y menos clics (2026-12-15, sin desplegar).** No trae migración: el paquete `INV_SYSTEM_PKG` lo crea el migrador.

- «Estado del sistema» (solo el administrador del sistema): ver [arquitectura](ARQUITECTURA.md#estado-del-sistema). La tarjeta de alta
  disponibilidad se movió ahí desde Configuración.
- «Mis tareas» y Ctrl+K abren el formulario de una vez (movimiento, mantenimiento, entrega, activo nuevo), sin pasar por la lista.
- Cada pendiente lleva al caso: el mantenimiento abierto, o la lista filtrada con su botón «Devolver». `atencion.test.ts` comprueba que
  ningún rol reciba un pendiente que lleve a una pantalla que no puede abrir (le pasaba a Compras con el stock y al auditor con los insumos).
- Los filtros de mantenimiento, consumibles y software quedan en la dirección.
- `verificar.sh` termina con error si algo falla; antes daba 0 siempre.

Queda a decisión del dueño: `ARCHIVELOG` en Oracle (hoy un daño del disco pierde hasta una hora de trabajo) y subir i18next (aviso
moderado; no es explotable aquí porque las traducciones son propias).

Los pendientes menores de la revisión quedaron resueltos el 2026-12-15:

- Escáner: relee el mismo código pasados 3 segundos o al cerrar la ficha, y solo ofrece «Asignar» para equipos de uso
  personal (no de uso general, insumos ni componentes; en lote los deja fuera y lo dice).
- Textos accesibles con el nombre del elemento en consumibles y mantenimiento.
- La toma muestra hasta 500 por lista con desplazamiento y dice cuántos hay en total.
- La baja en lote muestra cada equipo que falló con su motivo.
- La ficha del activo vuelve a leer el equipo después de sus diálogos y con los avisos en vivo.
- Unidades por completar: lo ya guardado no cuenta como cambio pendiente al salir.
- Consumibles: el mes en curso nunca está cerrado, así que el cambio de sede no toca un mes cerrado. El riesgo real era
  pasar existencia a otro país sin precio, y ya no se permite.
- Entradas y salidas: cuántos eventos no tienen costo (`sin_costo`), para que el total no parezca completo.
- Mantenimiento de un equipo dado de baja: sigue de baja y el kardex y el correo dicen «Baja».
- Devolver desde reparación: el área elegida debe ser de la sede del equipo.
- Traslado entre países con precio acordado también al asignar o transferir, con la opción «sin cargo» (ver
  [FASE_D](FASE_D.md#personas)).

### Corregido en este corte (2026-12-11 a 2026-12-14)

- Oracle 21c: filas equivocadas con `<> :bind` (ajuste de sesión global).
- Ubicaciones: no se repite el nombre bajo el mismo padre (estado, municipio, sede, edificio, nivel, área).
- Mantenimiento: el técnico ya no ve ni registra costos; al cerrar, el total es la suma de las acciones; editar una acción no borra el costo que anotó TI; tipos de mantenimiento con versión.
- Tipos de movimiento con `ROW_VERSION` y `If-Match` (antes dos personas podían pisarse).
- Un tipo de activo sin uso se puede quitar (su plantilla de valores permitidos lo impedía).
- Consulta ya no ve casillas de selección sin acciones en Activos.
- Campo de costo de las acciones del ticket que no dejaba escribir.
- Bloque 3 de la fase D (unir personas, cambio de país, traslado con precio acordado guardado) y el correo de quien tiene cuenta, solo editable desde «Usuarios y accesos».

## 9. Prompt para la siguiente sesión (Claude Code en Linux)

Copiar y pegar en Claude Code, dentro de `~/SW-INV-TI-PHP`:

```text
Trabajamos en el sistema Inventario TI (repo J4GS10/SW-INV-TI-PHP, rama main), que acabo de clonar en este equipo
Linux para seguir desarrollándolo. Antes de tocar nada:

1. Lee docs/TRASPASO_LINUX.md completo, luego docs/ARQUITECTURA.md, docs/FASE_D.md y el inicio de docs/ESTADO.md.
2. Guarda en tu memoria del proyecto las reglas de trabajo de la sección 7 de TRASPASO_LINUX.md (son mías y siguen
   vigentes: solo Oracle 21c y herramientas gratuitas, español, commits como J4GS10 sin coautores, pruebas masivas
   solo al final, producción como único entorno, nada de red corporativa por cable, cada rol ve solo lo que trabaja,
   DPI/DNI protegido, no restaurar documentos borrados) y que las decisiones de la fase D ya están tomadas.
3. Comprueba el entorno: docker y docker compose, git, graphify (instálalo con pipx si falta, como dice la sección 5)
   y genera el grafo con `graphify update .`. Dime qué falta instalar en vez de improvisar.
4. Corre `bash backend/herramientas/verificar.sh` y `bash frontend/test-support/run.sh` y dime el resultado.

Después sigue con los pendientes de la sección 8 en orden, empezando por la suite de navegador, tanda 2
(`AISLADO=SI MANTENER=SI bash herramientas/qa/e2e.sh --project=chromium`, desde backend/). Para cada falla busca la
causa y una solución profesional; si es un defecto real del sistema, corrígelo con su prueba; si es la prueba, corrígela.
Usa los skills de ECC para validar flujos, lógica, CRUD, reportería y seguridad, con énfasis en el uso de un usuario común.
No despliegues ni hagas push sin preguntarme. Respóndeme en español.
```
