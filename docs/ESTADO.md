# Estado del trabajo

Corte del 2026-12-17: versión 1.3.2. Lo de cada versión está en [versiones](VERSIONES.md); lo de abajo es el historial de trabajo anterior.

## Versión 1.3.2 (2026-12-17)

- **Qué trae:** ver [versiones](VERSIONES.md#132).
- **Validación antes de publicar**, todo en instalaciones aisladas, nada contra producción:
  - servidor: 667 pruebas sin fallas; las 12 que se omiten en esa suite son las de concurrencia, que corren con `herramientas/resistencia.sh` (13 pruebas, también en verde, con reinicio de la API a mitad de carga);
  - interfaz: 243 pruebas, TypeScript y ESLint sin errores;
  - navegador (Chrome, Firefox, Safari, Android, iPhone y la API): 337 pruebas en la vuelta final; las fallas de las vueltas anteriores se revisaron una por una con su traza;
  - primer arranque solo con la cuenta raíz (`SOLO_RAIZ=SI`), límites de peticiones de producción (`QA_LIMITES=produccion`) y réplica de respaldos a SFTP, SMB y S3.
- **Fallos reales que encontraron esas pruebas, corregidos:** el diálogo de licencias borraba la forma de activación elegida cuando otro usuario cambiaba un catálogo; en *Ubicaciones* un clic rápido podía abrir una entrada del nivel anterior; en *Nuevo ingreso* la sugerencia que llegaba tarde reemplazaba el proveedor, la fecha, la moneda o la sede ya elegidos; una pestaña nueva mandaba a iniciar sesión si las demás tardaban en responder (PC ocupado).
- **GitHub Actions:** `main` estaba en verde; lo que aparecía en rojo eran las propuestas de Dependabot (i18next y react-i18next por separado, el plugin de hooks de React que marcaba 97 errores, Symfony 8.1 mezclado con 8.2). Se actualizaron juntas aquí y Dependabot quedó configurado para no repetirlo.
- **Observación sin cambio:** las memorias y discos instalados dentro de un equipo conservan el estado «En Bodega» (la ficha dice en qué equipo están y no se pueden entregar sueltos), así que el filtro por estado los cuenta.

## Historial anterior

## Dónde está el sistema

- **Traspaso a Linux y tanda 2 del navegador (2026-12-14, sin desplegar):** el desarrollo sigue en un equipo Linux (Docker Engine 29, 32 GB). Verificación del backend (267 unitarias, PHPStan 8) y del frontend (181) en verde; suite de pantallas en Chromium, Firefox, WebKit, Android e iPhone en verde (133). Defecto real corregido: un inicio de sesión hecho mientras la página aún comprobaba la sesión se perdía y volvía a `/login`. Detalle en el [traspaso](TRASPASO_LINUX.md#tanda-2-en-linux-2026-12-14). Después, cobertura como usuario común (reportes, contabilidad, cierre del mes, faltantes, actas, DPI): 293 de 422 rutas y cuatro defectos reales corregidos (área legible en el reporte de la toma, tablas que cerraban el menú abierto al recargar, listas de personas que se vaciaban por su límite de consultas y respuestas tardías que pisaban a las nuevas); ver [cobertura](TRASPASO_LINUX.md#cobertura-como-usuario-común-2026-12-14).
- **Fase D, bloque 3 y validación por la interfaz (2026-12-11 a 2026-12-14, sin desplegar):** unir personas, cambio de país y traslado de equipos con precio acordado guardado (`FIN_ASSET_TRANSFER`), y el correo de quien tiene cuenta solo desde «Usuarios y accesos». Suite de navegador nueva como usuario común (`pruebas/usuario`, `pruebas/api/crud.spec.ts`) contra una instalación aislada (`AISLADO=SI`, `qa/aislado.sh`): tanda 1 en verde (82 pruebas). Defectos reales que encontró y quedaron corregidos: filas equivocadas de Oracle 21c con `<> :bind` (`_b_tree_bitmap_plans` en la sesión), ubicaciones repetidas bajo el mismo padre, costos de mantenimiento visibles y editables para el técnico y total en cero al cerrar, tipos de movimiento sin `ROW_VERSION` (`Version20261220000000`), tipos de activo sin uso imposibles de quitar, casillas de selección sin acciones para Consulta y el campo de costo del ticket. Detalle y pendientes: [traspaso](TRASPASO_LINUX.md#8-pendientes).

- **Fase D, bloques 1 y 2 (2026-12-10, desplegado):** intercambio de hostname con su rastro en el kardex, y unión de proveedores (Compras) y de modelos (ADMIN_TI) con vista previa: lo que se mueve, los datos distintos, campo por campo, y lo que impide unir. Marcas y catálogo técnico usan el mismo diálogo. El registro absorbido se archiva y apunta al destino (`Version20261218000000`); no se puede deshacer. Suite completa contra Oracle en verde, en cuatro grupos. Faltan personas y la pantalla de calidad de datos ([fase D](FASE_D.md)).
- **Flujo del backend en GitHub (2026-12-10):** fallaba porque `composer install` arrancaba la aplicación en `dev`, sin `SECRET_KEY`. Ahora instala con `APP_ENV=test`. Se comprobó con una simulación en un Linux limpio; falta verlo en GitHub tras el push.
- **Red y extensiones telefónicas (2026-12-10, desplegado):** las tarjetas de red de cada equipo tienen su propia tabla (`NET_INTERFACE`, `App\Network`): varias por equipo, MAC única en toda la empresa e IP única por sede, entre equipos en servicio y garantizado por Oracle (`Version20261217000000`). La IP se registra si es reserva por MAC o estática; con DHCP dinámica, no. Los rangos de cada sede (`NET_RANGE`) solo avisan si una IP queda fuera. Al cambiar de sede la IP se libera y queda como anterior; la baja libera también la MAC. IP y MAC dejaron de ser características del tipo de activo; el IMEI 2 es nuevo y ninguno de los dos se repite. Las extensiones (`TEL_EXTENSION`, `App\Telephony`) son del área o del puesto, pasan al aparato nuevo, no se repiten en la sede, se desactivan en vez de borrarse y guardan su historial; Compras consulta el directorio sin ver el aparato. Pantallas: *Red*, *Extensiones*, la sección *Red* de la ficha y la MAC en *Por completar*.
- **Alta de algo que ya existe (2026-12-10, desplegado):** proveedores, marcas, modelos, departamentos, cargos, personas y catálogos se comparan al crearlos (`#[ChecksDuplicates]`, `App\Duplicates`). Si está desactivado, la pantalla ofrece reactivarlo; si se parece a otro, pide confirmar que es distinto y lo deja en la auditoría (`CONFIRM_SIMILAR`). Un solo diálogo para todos los formularios (`DuplicateDialog`). La importación y el directorio no preguntan.
- **Una persona, un registro (2026-12-10, desplegado):** código de empleado único por país y documento de identidad (DPI/DNI) único (`Version20261216000000`). El documento se guarda cifrado con una huella HMAC; todos ven solo unas cifras y ADMIN_TI puede ver el completo (`GET /org/personas/{id}/documento`), con registro `VIEW_NATIONAL_ID` en la auditoría. El borrador del formulario no lo guarda en el navegador.
- **Sin duplicados desde Oracle (2026-12-10, desplegado):** los nombres de catálogo se comparan sin acentos, espacios ni signos (`ClaveFlexible`, la misma expresión en la aplicación y en los índices), un registro eliminado libera su nombre, el NIT no se repite entre proveedores y la serie es única por marca (`Version20261215000000`). En consumibles, software y unidades de medida los signos sí cuentan.
- **Origen del ingreso y orden de compra (2026-12-10):** cada ingreso tiene un origen (`INV_ORIGEN_INGRESO`, catálogo de Compras y ADMIN_TI) que decide qué exige: orden, factura, proveedor, donante, adjunto, equipo reemplazado, valor contable y condición del equipo. El código de orden (`OCGT260007`) se valida contra el país de la sede; el año distinto solo avisa. Los países tienen moneda y se agregó Perú (PEN). Una garantía confirmada pide la baja del equipo viejo. Se borraron las tablas del módulo de órdenes retirado (`Version20261214000000` y `Version20261214000100`, esta sin vuelta atrás: aborta si hay filas).
- **2026-12-09, desplegado:** el PC reinició y Docker Desktop no arrancó solo; se levantó a mano. El equipo pasó a la IP de Wi-Fi 192.168.7.127 y se ajustó el sitio con `instalacion.sh sitio 192.168.7.127 localhost`. Ese comando escribía `DOMAIN=a,b` sin espacio y **Caddy no arrancaba** («Site addresses cannot contain a comma»): el sistema quedó sin entrar unos minutos, hasta corregir `deploy/.env`. Corregido en `instalacion.sh` (escribe «, ») y la verificación previa detiene el despliegue si encuentra una coma sin espacio. El primer intento de despliegue se detuvo porque `backup_db` seguía *unhealthy* por un respaldo que falló al arrancar Docker, con Oracle aún sin estar listo; se reinició el contenedor y el segundo despliegue terminó bien (respaldo previo `inventario_20261209_154938.dmp`, sin migraciones, prueba de humo y de red en verde). Van en este despliegue: la ficha de un equipo ya no vuelve a *Información* con cada aviso en vivo (`AssetDetailDialog.tsx`), y `e2e.sh` sube también `RATE_LIMIT_LOGIN_IP` para la ventana. Detalle de las 7 fallas de la suite del 2026-12-08 en pendientes.
- **Decisiones del 2026-12-09:** reabrir un mes cerrado lo permite un ADMIN_TI (con motivo y auditoría); procesadores y sistemas operativos pasan a un catálogo maestro (fabricante, familia, generación, modelo) con alta en línea sin duplicados, para reportes limpios; cuenta `INVENTARIO_LECTURA` de solo lectura para todas las sedes, con 1521 y 9001 solo en `127.0.0.1`.
- **Cuenta de consulta (2026-12-09, desplegado):** `INVENTARIO_LECTURA`, solo SELECT, todas las sedes (no puede fijar el contexto, y sin contexto el VPD no filtra) y sin secretos: 14 tablas con columnas de secreto se leen por vistas `LEC_*` (`AppsquemaPermisosLectura`, convergente, con prueba unitaria; ante la duda una columna se oculta). La crea `desplegar.sh` como sysdba con la clave de `deploy/.env`. Acceso a demanda: `instalacion.sh oracle consulta` (proxy nginx en 127.0.0.1 por 60 minutos; Oracle sigue sin puertos y en su red sin salida). Probado como la cuenta: 2 sedes y 30 activos, igual que el dueño; el hash directo y cualquier escritura fallan; por el proxy desde Windows. Se descartó publicar 1521 y 9001: Oracle y MinIO solo están en la red interna sin salida.
- **Reabrir un mes cerrado (2026-12-09):** un ADMIN_TI lo reabre desde *Cierre mensual* con un motivo de 10 a 500 caracteres (`POST /inventario/cierre-mensual/reabrir`). La foto del cierre no se borra: queda marcada con quién, cuándo y por qué (`Version20261210000000`: `MEC_Reopened_At`, `MEC_USU_Reopened_By`, `MEC_Reopen_Reason`), se ve en el historial del mes y en la auditoría (`MONTH_END_REOPEN`), y el mes se puede volver a cerrar con una foto nueva: la clave única vale solo para los cierres vigentes. La importación inicial y las comprobaciones de alcance cuentan solo los cierres vigentes. Prueba de integración: `BusinessRulesTest::testAnITAdministratorReopensAClosedMonth…`.
- **Catálogo técnico (2026-12-09):** procesador, sistema operativo y tarjeta gráfica ya no se escriben a mano: se eligen de `CAT_COMPONENT` (fabricante, familia, generación y modelo exacto), con búsqueda y alta en el mismo campo para TI y técnicos. Una segunda escritura del mismo componente se rechaza con `COMPONENT_ALREADY_EXISTS:<id>` y la pantalla elige el existente: la clave normalizada (`AppComponentsDomainComponentKey`) ignora mayúsculas, espacios, guiones, acentos, «(R)», «Corporation» y ordinales («11th», «11.ª», «11va», «Gen 11»), y es única entre los vigentes. Cada valor apunta a su componente (`ESP_CMP_Component`, `MSP_CMP_COMPONENT`) mediante los disparadores `TRG_ESP_COMPONENT` y `TRG_MSP_COMPONENT`, que rechazan lo que no está en el catálogo. ADMIN_TI corrige (los activos toman el nombre nuevo), desactiva y fusiona duplicados (alcance global); el *Uso en activos* cuenta activos y personas con custodia abierta por fabricante, familia, generación o modelo. Cualquier otra característica puede volverse catálogo (tipo de dato *Catálogo técnico*), por ejemplo para cámaras o drones. Por decisión del usuario se borraron los valores escritos a mano de esas tres características (había 0). Precarga: 70 procesadores, 21 sistemas operativos y 16 tarjetas gráficas, por familia (`Version20261211000000`). Pruebas: `ComponentKeyTest`, `ComponentCatalogTest`.
- **Datos con formato en todo el sistema (2026-12-09):** cada característica estándar tiene una sola definición (`App\Catalogo\Domain\StandardSpecifications`: tipo de dato, unidad, rango y lista cerrada), que usan la plantilla con que nace un tipo de activo y la migración `Version20261212000000`, que convirtió las que seguían en texto libre. Potencia (VA), Contador de páginas y Puertos son números con rango; Tipo de RAM, Velocidad (MHz), Tipo de disco, Interfaz y Tecnología de impresión son listas cerradas; Impresión a color es sí/no. Tipos de dato nuevos `IP`, `MAC` e `IMEI`: se guardan en una sola escritura («aa-bb-cc-dd-ee-ff» → `AA:BB:CC:DD:EE:FF`, «192.168.001.010» → `192.168.1.10`, IMEI con dígito de control) y no se repiten entre activos en servicio (MAC e IMEI en toda la empresa; IP dentro de la sede, cuya red es propia): `SpecificationRules::normalizeForAsset`, con 409 `MAC_ADDRESS_ALREADY_EXISTS`, `IP_ADDRESS_ALREADY_EXISTS`, `IMEI_ALREADY_EXISTS`. Nunca son valor de fábrica de un modelo (`SPECIFICATION_VALUE_PER_UNIT`). Una lista agregada desde la ficha de un activo cuyo tipo no tiene lista propia usa la de otros tipos o la estándar: nunca queda como texto libre. Los equipos con procesador recibieron, opcionales, Tarjeta Gráfica, Tipo de RAM y Tipo de disco. Fuera de las características: el hostname es un nombre de red válido en mayúsculas (RFC 1123, `INVALID_HOSTNAME`) y la serie va en mayúsculas y sin espacios (`App\Dominio\IdentificadoresActivo`, en el alta, la edición, la importación, la asignación y el ingreso por Compras); proveedores sin repetir nombre ni identificación fiscal aunque cambie un punto o un guion (`SUPPLIER_TAX_ID_ALREADY_EXISTS`); los nombres de los catálogos, proveedores y consumibles se comparan sin mayúsculas, acentos, espacios ni signos (`App\Db\ClaveFlexible`: «H.P.» = «HP»). Las pantallas avisan mientras se escribe (`utils/specFormats.ts`). Pruebas: `FormattedValuesTest`, `FormattedDataTest`, `specFormats.test.ts`.

- **2026-12-08, desplegado (sin subir a GitHub):** brechas de seguridad, funcionalidad, usabilidad y resistencia (revisión con agentes ECC), todas corregidas en código; además, modalidad de trabajo de las personas (`Version20261209000000`) y avisos en vivo que no se cortan mientras la sesión siga abierta. El detalle está en [versiones](VERSIONES.md), 1.0.1. Pasaron tsc, eslint, vitest (138), las 206 pruebas unitarias del backend (con las nuevas), PHPStan y ShellCheck. Primer intento de despliegue fallido: `Calendario` estaba en `src/Dominio/`, que no se registra como servicio, y el migrador no arrancó (el esquema no cambió). La API quedó respondiendo 500 unos dos minutos, hasta `desplegar.sh revertir`, que volvió a las imágenes anteriores. Se registró el servicio, `pruebas.sh` valida ahora el contenedor (`lint:container`) en todas sus modalidades, y el segundo despliegue terminó bien, con las migraciones `Version20261208000000` y `Version20261209000000`. Validación formal (2026-12-08): suite completa del backend sobre producción, 449 pruebas en verde con la base idéntica al terminar. Dos fallas de `DirectorioTest` se corrigieron: los dobles de Samba AD quedaban bloqueados como internos y ahora los exime `DESTINOS_INTERNOS_PERMITIDOS` en `.env.test`. La revisión de servidores internos dejó de resolver por DNS cada nombre de servicio, que tardaba más de 15 s al guardar la integración; ahora lee las redes del contenedor en `/proc/net/route`. La suite de navegador la detuvo Claude Code por falta de memoria en el equipo; quedan 4 fallas por revisar al repetirla, ver pendientes. Su ventana quedó abierta y se cerró a mano: respaldo restaurado y sin datos `qa_*`. Ese corte mostró que el agente de alta disponibilidad volvía a levantar la API durante las ventanas. Ahora `ventana_produccion.sh`, `desplegar.sh restaurar` y `migrar_bucket.sh` lo detienen, la ventana guarda su huella en `deploy/.ventana_huella`, `ventana_produccion.sh cerrar` cierra una que haya quedado abierta y `desplegar.sh` no despliega con una ventana abierta. Comprobado: respaldos «leído completo», réplica cifrada (`cifrado/`, cabecera de rclone crypt), reloj y disco en la verificación previa. Antes quedaba pendiente comprobar un respaldo «leído completo», la réplica cifrada y las pruebas de integración de adjuntos, salud, tomas, mantenimientos y cierre mensual.
- **Al 2026-12-02** (ver «Pruebas completas y mejoras 10 a 19» más abajo): producción en `https://192.168.7.105` con `sa` (clave temporal intacta), 10 cuentas de prueba por rol (`app:test-accounts`, incluida `escaner1`) y un juego pequeño de datos (`app:demo-data --registros=5`). GitHub `main` en `efb8ad0`, subido el 2026-12-02.
- Producción es el único entorno (proyecto compose `inventario`). Reinstalado de cero el 2026-12-01 solo con `sa`; antes, el 2026-11-25 ([pruebas por rol](PRUEBAS_POR_ROL.md)).
- Docker se limpió otra vez el 2026-11-25, a pedido: «solo lo reciente, lo formal».
  - Se borraron las imágenes de reversión `:anterior`, 166 volúmenes anónimos de pruebas viejas, la red `inv_php_pruebas` y 14,8 GB de caché de construcción.
  - Quedó solo el proyecto `inventario` con sus cinco volúmenes de datos (Oracle, MinIO, adjuntos y los dos de Caddy), más las imágenes de trabajo: `inventario-php-dev`, `inventario-frontend-check`, `inventario-qa-e2e`, `inventario-samba-ad-pruebas`, mailpit, shellcheck y graphify.
  - El siguiente `desplegar.sh` construye sin caché, así que va con Wi-Fi sin cable. Ese despliegue vuelve a crear `:anterior` para poder revertir.
- Ficha del equipo › *Componentes*:
  - Arriba van el resumen y las acciones.
  - Los instalados se agrupan por tipo y cada característica aparece como etiqueta.
  - El retiro ofrece motivos de un clic, y el historial muestra los tres últimos eventos, con «Ver todo».
  - El alta arranca en el modelo, Enter en la serie registra, y «Registrar y seguir con otro igual» deja tipo, modelo y características para la siguiente pieza.

## Hecho en esta tanda

| Commit | Qué | Validado en producción |
|---|---|---|
| `1785863` | El serial de una licencia va enmascarado («•••• 9876») y se ve solo al revelarlo, con auditoría y kardex. Una sola descarga para toda la app (`saveBlob`), que Firefox ya no corta. Filtros de Activos accesibles | Sí |
| `bc7a41f` | En el tipo de activo, las especificaciones aparecen como componentes que admite | Sí |
| `894659f` | Componente nuevo registrado e instalado en un paso desde el equipo. Un alta copia los valores de fábrica del modelo, y el contexto del modelo trae `ultima_compra`. Los tipos de componente nacen con sus características por nombre. Autorrelleno en tipos, modelos y licencias | Sí |
| *(último)* | Ingreso a bodega: sección «Lo que registró Compras» y campos de clasificación en una grilla que se acomoda al ancho. El técnico ve qué archivos adjuntó Compras, pero no los abre | Sí (ingreso.spec y navegacion.spec, 24 en verde) |

### Cómo funciona ahora

- **Componentes:** en el equipo, *Componentes › Registrar componente nuevo*.
  - Se elige el tipo (solo los que admite el equipo) y el modelo; si el modelo no existe, se crea ahí mismo.
  - Las características vienen llenas con los valores de fábrica del modelo. Basta con escribir la serie y, si el rol ve costos, el costo.
  - Sede, área, fecha, garantía, proveedor, factura y moneda salen del equipo.
  - Lo que se escribe por primera vez queda como valor de fábrica del modelo.
  - Cada componente instalado se lee con su tipo, modelo y características.
- **Plantillas de componente por nombre:**
  - RAM: capacidad, tipo y velocidad.
  - Disco: capacidad, tipo e interfaz.
  - Batería: mAh, salud y ciclos.
  - Tarjeta gráfica: memoria de video y chipset.
  - Procesador: modelo, núcleos y frecuencia.
  - Fuente: potencia.
  - Red: velocidad. La MAC va en la sección «Red» de la ficha.
- **Autorrelleno:**
  - El alta de un activo arranca con fecha de hoy.
  - Costo, moneda y garantía salen de la última unidad del mismo modelo; el costo solo para quien ve costos.
  - El prefijo de un tipo sale de su nombre y la marca de un modelo sale del inicio de su nombre.
  - Una licencia empieza hoy.
- **Ingreso a bodega:** TI ve el proveedor, el documento, la fecha, la sede, la moneda, las notas y quién lo registró, además de la lista de archivos.
  - Abrir la factura sigue siendo solo para Compras, Administración de TI y Auditoría, porque muestra precios. Lo decidió el usuario el 2026-11-25.

### Catálogo de activos rehecho (2026-11-25, en código, sin desplegar)

- **Tipos de activo:** una sola pantalla en tres pasos: 1. ¿Qué es? (nombre, prefijo, clase y categoría contable), 2. ¿Qué se anota de cada equipo? (características, con orden, obligatorias y valores permitidos, y se crean ahí mismo con su tipo de dato y unidad) y 3. ¿Qué componentes internos lleva?
  - Arriba, la lista «Listo para registrar activos» (`typeReadiness.ts`).
  - La tabla de tipos muestra características, componentes, categoría y estado.
  - «Especificaciones por tipo» dejó de ser una lista aparte: vive dentro del tipo, y los enlaces viejos redirigen.
  - «Tipos de especificación» ahora se llama «Biblioteca de características».
- **Componentes obligatorios** (migración `Version20261126000000`: `TCP_Obligatorio` y `TCP_Cantidad` en `INV_TIPO_COMPONENTE`):
  - El tipo dice qué componentes exige y cuántos.
  - Al registrar un equipo, la pantalla de éxito los pide ahí mismo, y «Terminar después» los deja pendientes.
  - Lo pendiente se ve en la ficha (aviso con un botón por componente) y en la bandeja (`COMPONENTES_POR_REGISTRAR`).
  - `PUT /cat/tipos-activo/{id}/componentes` acepta ids (como antes) u objetos `{tipo, obligatorio, cantidad}`, y `GET …?detalle=1` devuelve el detalle.
- **Métodos de activación:** los 14 campos de cada fila (7 interruptores sin texto propio, que decían todos «Pide detalle escrito», y 7 etiquetas) pasan a un diálogo «Qué pide al registrar». Muestra cada dato con su explicación, el nombre en el formulario y una vista previa. Sirve para cualquier catálogo con campos `…_Pide_X` / `…_Etiqueta_X`.
- **Pruebas:**
  - Backend: `ActivosTest::testComponentesObligatoriosQuedanPendientesHastaRegistrarlos`.
  - Navegador: segunda prueba de `ui/componentes.spec.ts` (tipo configurado en el diálogo, y su equipo avisa del componente que falta).

**Validación del 2026-11-25 23:42–00:25:**
- Desplegado con el respaldo `inventario_20261125_234221.dmp` y la migración `Version20261126000000` aplicada.
- Backend: 344 pruebas en verde (12 omitidas) y huella idéntica.
- Navegador: 149 en verde y 7 fallidas, todas corregidas:
  - **El aviso tapaba Guardar:** los avisos salían abajo a la derecha, encima de los botones de los diálogos. Se movieron arriba al centro (`App.tsx`). Era un defecto real de la interfaz.
  - **La búsqueda contaba como escritura:** `componentes.spec` contaba `POST /search`, que solo lee.
  - **Navegaciones cortadas tras el login:** en Firefox y WebKit, en `componentes.spec` y en `login.spec` (MFA en WebKit).
- 2026-11-26 13:54: frontend desplegado (respaldo `inventario_20261126_135449.dmp`). Repetición de `componentes.spec` y `login.spec` (respaldo `inventario_20261126_140328.dmp`, huella idéntica): 42 en verde, 4 fallidas. Causas y arreglos:
  - El tipo recién creado quedaba en la página 2 de «Tipos de activo» (17 tipos, 10 por página) y la pantalla no tenía buscador: se agregó «Buscar por nombre o prefijo…» (es/en/it).
  - En WebKit la lista de «Agregar un componente» quedaba fuera de la vista: el selector resalta la primera opción (`autoHighlight`), así que Enter la elige; la prueba usa Enter.
  - WebKit: tras el login del SUPER_ADMIN hay una segunda redirección a /usuarios; `irA` (reintento único) pasó a `pruebas/soporte.ts` y lo usan ambos specs.
  - tsc, eslint, vitest (56/56) y la carga de los specs en verde. Falta desplegar y repetir esos dos specs.
- 2026-11-26 15:11: desplegado (respaldo `inventario_20261126_151144.dmp`). Arreglos de la segunda repetición:
  - Prefijo libre (`prefijoLibre` en `utils/prefijo.ts`, con pruebas): el tipo sugiere un prefijo que nadie usa (BQA → BQA2…) y el componente creado al vuelo lo toma igual, reintentando hasta 3 veces si otro usuario lo ocupa en el mismo instante.
  - 32 códigos de error del backend sin texto en `api_errors` (ASSET_TYPE_PREFIX_ALREADY_EXISTS, *_ALREADY_EXISTS, GOODS_RECEIPT_*, INTERNAL_SERVER_ERROR…) traducidos en es/en/it.
  - Métodos de activación (captura del usuario): la descripción va bajo el nombre, el diálogo «Qué pide» explica el rótulo vacío, y una prueba nueva recorre el Centro de catálogos comprobando que ninguna pantalla muestra claves sin traducir. Usa su propia cuenta TOTP, `qa_catalogos_ti`.
  - Login.spec en verde en los 3 navegadores; `componentes.spec` 1 y 3 en verde, la 2 pendiente de repetir con los prefijos libres.
- 2026-11-26 15:25, incidente: la corrida de `componentes.spec` se cortó por falta de memoria, pero `e2e.sh` siguió vivo; al cerrar la ventana a mano hubo dos restauraciones a la vez y las filas quedaron duplicadas (INV_ACTIVO 168). La huella lo detectó y el sistema quedó detenido. 16:38: restaurado una sola vez `inventario_20261126_152551.dmp` (previo a la prueba), migrador al día, las 90 tablas con las mismas filas que el registro del respaldo y prueba de humo en verde. Lección: antes de restaurar a mano, comprobar con `ps -ef | grep e2e.sh` que no quede otra corrida.
- 2026-11-26 17:00, desplegado (pedido del usuario al configurar «Laptop»):
  - Al abrir un tipo existente se borraba su prefijo: el efecto que propone el prefijo de un alta corría con el estado del render anterior. Ahora mira la prop `typeToEdit` y al editar no lo toca.
  - Los pasos 2 y 3 pedían lo mismo (Memoria RAM como característica y como pieza). Ahora se llaman «Datos de la ficha del equipo» (lo del equipo completo: procesador, pantalla, sistema operativo) y «Piezas internas con número de serie» (lo que se cambia o pasa a otro equipo, con su propio código y datos). Al agregar una pieza que ya estaba como característica, sale de las características con un aviso; si un tipo ya las tiene repetidas, el paso 2 lo advierte con el botón «Quitar de aquí» (`specComponentOverlap.ts`, con pruebas). tsc, eslint y vitest 60/60 en verde.
- 2026-11-26 17:40, desplegado: visor de archivos sin descargar (`components/file-preview/`, sin dependencias nuevas).
  - PDF con el visor del propio navegador dentro de la página; imágenes con zoom, ajuste y giro; texto y CSV (como tabla, 200 filas). Word y Excel muestran «Vista previa no disponible» con el botón de descarga. Si el navegador no muestra PDF en la página (Chrome en Android), ofrece abrirlo en una pestaña o descargarlo. Flechas ← → pasan de un archivo a otro; siempre hay Descargar.
  - Dónde: adjuntos del activo (clic en el nombre, la miniatura o «Ver»), documentos del ingreso a bodega («Ver», solo con permiso de documentos de compra) y los PDF que genera el sistema (actas de entrega y descargo, acta de recibido, etiquetas, acta consolidada de la persona); el Word de las actas se sigue descargando.
  - CSP de nginx: `frame-src 'self' blob:` (el PDF va en un marco con la dirección local del archivo). Las imágenes SVG no se muestran.
  - tsc, eslint y vitest 69/69 en verde. Falta la prueba de navegador (entra en la próxima ventana).
- 2026-11-26 18:32, ventana aprobada (respaldo `inventario_20261126_183218.dmp`, huella idéntica al cerrar): `componentes.spec` y el nuevo `visor.spec` (cuenta propia `qa_visor_ti`). 11 en verde, 1 fallida: en WebKit el PDF del visor quedaba en blanco, porque Safari aplica al archivo local (blob:) la CSP de la página y `frame-ancestors 'none'` le prohíbe ir en un marco. Arreglo desplegado: `frame-ancestors 'self'` (ningún otro sitio puede incrustar el sistema; X-Frame-Options sigue en DENY). Falta repetir `visor.spec`.
- 2026-11-26 19:20, desplegado: la devolución pregunta qué software se libera (pedido del usuario: devolvió la LAP 13 y sus licencias quedaron ocupadas).
  - Causa: la baja y la salida de una persona liberaban las licencias del equipo; la devolución no hacía nada con ellas.
  - Devolución de un equipo: el diálogo muestra las licencias instaladas, todas marcadas para liberar; quien opera desmarca las que siguen con el equipo. `POST /trazabilidad/devolucion` acepta `liberar_instalaciones` (ids). Una instalación que no está activa en ese equipo hace fallar toda la devolución (409 `INSTALLATION_NOT_FOUND_OR_ALREADY_REMOVED`). Responde `licencias_liberadas`.
  - En lote: si los equipos tienen software, se pregunta una vez (liberar o dejar instaladas), sin respuesta por defecto. `POST /trazabilidad/devolucion-lote` acepta `liberar_software`.
  - Cada licencia liberada devuelve cupo y clave, queda en el kardex (LICENCIA_RETIRADA, «Devolución del equipo») y en la auditoría (UNINSTALL). Si no se pudo leer el software del equipo, no se deja devolver.
  - Lo ya devuelto antes de este cambio no se tocó: las licencias de la LAP 13 se liberan desde la pestaña de software del equipo.
  - PHPStan sin errores, 121 unitarias, tsc, eslint y vitest 73/73. Prueba de integración nueva `TrazabilidadTest::testDevolucionPreguntaQueSoftwareSeLibera`, pendiente de correr (necesita ventana).
- 2026-11-26 19:55, desplegado (el usuario probó y «no funciona»; y el QR «no lleva a nada»):
  - Devolución: sí funcionaba, pero LAP00013 se devolvió a las 19:04, antes del despliegue de las 19:20, y las dos pruebas siguientes (LAP00005 en lote, TEC00014) eran de equipos sin software, donde el diálogo no mostraba nada. Ahora siempre lo dice: «Software revisado: este equipo no tiene licencias instaladas». LAP00013 sigue con Microsoft 365 y Windows ocupados (instalaciones 1 y 2): se liberan desde su pestaña de software.
  - QR: la etiqueta guardaba solo el código (LAP00013), que la cámara del teléfono lee como texto. Ahora guarda la dirección de la ficha, `FRONTEND_BASE_URL/activos/<código>` (`Documentos/Etiquetas::enlace`). El escáner del sistema ya aceptaba direcciones (`codigoDeQr`), así que las etiquetas viejas siguen sirviendo ahí; para el teléfono hay que reimprimirlas. Sin sesión, el login vuelve a la ficha pedida (`utils/destinoLogin.ts`, con pruebas; solo rutas internas).
  - Dirección del sitio: `FRONTEND_BASE_URL` apuntaba a 192.168.7.115, pero el PC está hoy en 192.168.7.105. Se agregó la .105 a `DOMAIN` y `BACKEND_CORS_ORIGINS`, y `FRONTEND_BASE_URL` y `TLS_DEFAULT_SNI` pasaron a ella (procedimiento de MANUAL_OPERACION.md), con `desplegar.sh subir`. Si la red cambia, los QR nuevos llevan la IP de ese momento: hace falta un nombre fijo (DNS), ver PENDIENTES.md.
  - `qr.spec` actualizado: los QR del lote deben ser `URL_QA/activos/<código>`. tsc, eslint, vitest 75/75, PHPStan y 121 unitarias en verde.
- 2026-11-26 20:00–20:20, ventanas aprobadas por el usuario (huella idéntica en las tres; producción arriba):
  - `pruebas_produccion.sh --filter 'TrazabilidadTest|ArchivosTest'`: 18/18, incluida la devolución que pregunta qué software liberar.
  - `qr.spec` + `visor.spec` (5 proyectos: Chromium, Firefox, WebKit, Android, iPhone): 26 en verde; el visor ya pasa en WebKit. Fallaba la prueba del lote del escáner porque esperaba que «Etiquetas» descargara el PDF, que ahora se abre en el visor; se ajustó (abre el visor, Descargar y lee los QR) y, repetida, 5/5 en verde: los QR son la dirección de la ficha.
- 2026-11-26 20:32, desplegado (migración `Version20261127000000`): la dirección pública la configura el administrador del sistema.
  - Pedido del usuario: el nombre será `lombardi.inventario.group`, con IP fija, y lo debe poder configurar el SUPER_ADMIN. El DNS queda pendiente del área de redes.
  - `SYS_CONFIGURACION.SYS_URL_Publica` (vacía por defecto). *Configuración → Dirección del sistema* la edita (solo SUPER_ADMIN; `PUT /gov/config`, https con nombre o IP y puerto opcional, sin ruta; se guarda en minúsculas; null vuelve a la del servidor) y muestra cómo queda el QR. `GET /gov/config` devuelve también `url_publica_servidor`. Las etiquetas usan `ConfiguracionGlobal::urlPublica()`.
  - `deploy/.env`: `lombardi.inventario.group` agregado a `DOMAIN` y `BACKEND_CORS_ORIGINS`; el servidor ya responde con ese nombre (comprobado con `curl --resolve`). `FRONTEND_BASE_URL` sigue en la IP actual mientras no exista el DNS.
  - PHPStan, 121 unitarias, tsc, eslint y vitest 75/75 en verde. `GobiernoTest::testDireccionPublicaParaLosQr` escrita, pendiente de ventana.
  - Ojo: con el Wi-Fi como red *Pública*, el firewall no deja entrar al teléfono (ver PENDIENTES.md), tampoco por el QR.

## En curso: rol «Escáner» y código de operador (acordado el 2026-11-26)

Decisiones del usuario:
- Dispositivo: los dos usos. Una tableta o teléfono compartido de bodega con la cuenta «Escáner», y el teléfono propio de cada técnico con su cuenta. En ambos casos, antes de guardar un cambio se pide el código de operador.
- El rol «Escáner» (ESCANER) ve una sola pantalla, pensada para el teléfono:
  - Qué ve del equipo escaneado: datos, estado, componentes y sus detalles, software instalado, quién lo tiene asignado y el historial de todo eso.
  - Qué puede hacer: asignar o entregar, devolver o liberar (con la pregunta del software), transferir y reportar una falla (ticket de mantenimiento).
  - No ve costos, reportes, catálogos ni configuración, y respeta el alcance por sede.
- Código de operador: lo tienen solo ADMIN_TI y TECNICO.
  - Son 6 dígitos que cada uno define en su perfil. Se guardan con hash, nadie los ve y el administrador solo puede restablecerlos.
  - No se aceptan códigos obvios y se bloquea tras 5 intentos fallidos.
  - Solo vale dentro de una sesión abierta y si el rol del dueño permite la acción.
- Registro: el kardex y la auditoría guardan quién autorizó (el dueño del código) y la cuenta desde la que se hizo.

Fase 1, base de datos y backend: desplegada el 2026-11-26 a las 21:05 (migración `Version20261128000000`). Sin commit.
- Rol `ESCANER` en `Roles` y en `CK_USUARIO_ROL_VALIDO`. Se suma a NEGOCIO, CON_ALCANCE, LECTURA_PERSONAS, LECTURA_SOFTWARE y SIN_COSTOS; no está en OPERATIVO, así que no escribe nada por sí mismo. La VPD lo trata como cualquier rol con alcance por sede.
- Código de operador:
  - Se guarda en `INV_USUARIO.USU_Codigo_Operador_Hash` (Argon2id), junto con `USU_Codigo_Operador_En`, `USU_Codigo_Intentos` y `USU_Codigo_Bloqueado_Hasta`.
  - La regla está en `Dominio/CodigoOperador`: 6 dígitos, sin repetidos, secuencias ni códigos obvios. Solo pueden tenerlo ADMIN_TI y TECNICO.
  - El servicio es `Seguridad/CodigosOperador`. Un usuario inexistente o un código incorrecto dan la misma respuesta, y 5 fallos bloquean el código 15 minutos; cada fallo queda auditado como OPERATOR_CODE_FAILED.
- Rutas con `#[ConCodigoOperador]`: `POST /trazabilidad/movimientos`, `/devolucion`, `/transferencia`, `/movimientos/revertir`, `/entrega-lote`, `/devolucion-lote` y `POST /mantenimiento`.
  - Si llegan las cabeceras `X-Operator-User` y `X-Operator-Code`, o si la cuenta es ESCANER, `AutenticacionListener` verifica el código. Luego la petición corre como el dueño del código (`Autenticador::actuarComo`: sus roles, sus sedes y el contexto VPD) y `Seguridad/Delegacion` guarda la cuenta de origen.
  - ESCANER sin código recibe 403 `OPERATOR_CODE_REQUIRED`. Las demás cuentas operan igual que antes cuando no envían código.
- Registro: el kardex guarda `USU_Usuario` del dueño del código y `KDX_Detalle.cuenta`; la auditoría guarda el dueño y `desde_cuenta`.
- Rutas nuevas: `PUT /me/operator-code` (`{code, current_password}`, solo OPERATIVO), el estado del código en `GET /me` (`operator_code`) y `POST /org/usuarios/{id}/operator-code/reset` (solo SUPER_ADMIN).
- Frontend: ESCANER se puede elegir al crear una cuenta, con su nombre traducido, y hay textos para los seis errores `OPERATOR_CODE_*`.
- Pruebas: PHPStan sin errores, 133 unitarias (incluida `CodigoOperadorTest`), tsc, eslint y vitest 75/75. La prueba de integración `Integracion/CodigoOperadorTest` está escrita y espera ventana de producción.
- Siguiente: fase 2, el código en el perfil y el restablecimiento en Usuarios.

Ventana del 2026-11-26 a las 21:20 (huella idéntica):
- `CodigoOperadorTest`, `GobiernoTest`, `RoleResponsibilitiesTest` y `TrazabilidadTest` en verde, salvo un intento fallido del código que daba 500 (ORA-00932: `CASE` con un TIMESTAMP enlazado).
- Se separó en dos UPDATE y, al vencer el bloqueo, el contador vuelve a cero. Repetida, 15/15 en verde.
- Commit `2f4af53`, sin push.

Fases 2 y 3, desplegadas el 2026-11-26 a las 21:50. Sin commit al cerrar esta nota.
- Perfil: «Código de operador» en Seguridad de la cuenta (`features/auth/security/OperatorCodeSection.tsx`). Solo TI y técnicos lo ven. Muestra su estado (definido, sin definir o bloqueado hasta) y el formulario (código, repetirlo y la contraseña actual). La regla del lado del cliente está en `utils/operatorCode.ts`, con pruebas.
- Usuarios: la acción «Restablecer código de operador» (solo SUPER_ADMIN, y solo si la cuenta lo definió). La cuenta trae `codigo_operador_configurado`.
- Interceptor `features/operator-code/OperatorCodeProvider.tsx`:
  - Pide el código antes de enviar las 7 rutas con código (`operatorCodeRoutes.ts`, con pruebas) cuando la cuenta es ESCANER, o cuando una pantalla de escaneo está abierta (`useScannerMode`; también a TI y técnicos).
  - Si la petición ya trae `X-Operator-Code` (reintento o refresco del token), no pide de nuevo.
  - Cancelar devuelve `OPERATOR_CODE_CANCELLED`, sin reintento ni cierre de sesión.
  - En la cuenta compartida recuerda el último usuario, nunca el código.
- Escáner (ESCANER):
  - Entra directo a `/scanner`; el menú solo muestra el escáner y `/activos` lo devuelve ahí.
  - El QR (`/activos/<código>`) lo lleva a `/scanner?codigo=…` con el equipo abierto.
  - Ve la ficha completa (información, software, componentes e historial), sin costos.
  - Puede asignar, devolver, transferir y reportar una falla; la falla abre el diálogo de mantenimiento en la misma pantalla. Lo demás queda oculto.
- Pruebas: tsc, eslint, vitest 83/83 (incluido el interceptor), PHPStan y unitarias en verde. La prueba de navegador `ui/escaner.spec.ts` (cuentas `qa_escaner` y `qa_tecnico_codigo`) quedó escrita, pero el clasificador del modo automático bloqueó la ventana e2e: la corre el usuario con `!`.
- 2026-11-26 21:59, ventana corrida por el usuario (respaldo `inventario_20261126_215925.dmp`, huella idéntica): `escaner.spec` 5/5 en verde y `qr.spec` 26 de 31.
  - Las 5 fallas eran de la prueba del lote: esperaba los QR con la dirección de pruebas, pero en producción ya hay una dirección pública configurada (`https://inventario.lombardi.group`) y los QR la usan, como corresponde. La prueba ahora comprueba `https://…/activos/<código>` con cualquier dirección.
  - Atención: esa dirección no coincide con el nombre que dio el usuario (`lombardi.inventario.group`, el que atiende el servidor), y ninguno de los dos existe todavía en el DNS. Las etiquetas que se impriman ahora no abren en el teléfono. Mientras no exista el DNS, conviene dejar vacía la Dirección del sistema.
- 2026-11-26 22:20: el usuario fijó como formal `inventario.lombardi.group`, el que ya tenía guardado en Configuración.
  - En `deploy/.env`, `DOMAIN` y `BACKEND_CORS_ORIGINS` cambiaron `lombardi.inventario.group` por `inventario.lombardi.group`, y se subió con `desplegar.sh subir`. El servidor ya responde con ese nombre: `curl --resolve` dio 200 en `/health` y en `/activos/…`, con el certificado de Caddy para ese nombre.
  - `FRONTEND_BASE_URL` sigue en la IP hasta que exista el DNS.
  - Los pasos para crear y validar el nombre están en MANUAL_OPERACION.md, «Nombre formal».
- 2026-11-26 22:40: el DNS queda pendiente a pedido del usuario. El procedimiento profesional en Active Directory está en [DNS_ACTIVE_DIRECTORY.md](DNS_ACTIVE_DIRECTORY.md):
  - Reserva DHCP del servidor.
  - Zona dedicada `inventario.lombardi.group`, integrada en AD, sin la zona completa `lombardi.group`.
  - DNS del Wi-Fi interno.
  - Validación en 6 puntos.
  - Raíz de Caddy por GPO y en los teléfonos.
  - Ajustes de `deploy/.env`, operación, reversión, problemas frecuentes y registro del cambio.
  - Sin AD, las alternativas son el DNS público del dominio o el DNS local del firewall.

## Plan de mejoras de la auditoría: avance

### Mejora 1, borradores de formularios (desplegada el 2026-11-30)

- Desplegada por cable, a pedido del usuario, con la CA corporativa como secreto del build. Respaldo `inventario_20261130_141325.dmp`, prueba de humo en verde y sin migraciones.
- Ventana de `ingreso.spec` (respaldo `inventario_20261130_141454.dmp`, huella idéntica al cerrar):
  - El borrador pasó en Chromium, Firefox y WebKit.
  - La prueba vieja del flujo completo falló en su último paso: esperaba que «Acta de recibido» descargara el PDF, que desde el 2026-11-26 se abre en el visor.
  - Ya se ajustó (abre el visor, Descargar y Cerrar). Falta repetirla.
- Decisión del usuario: al cerrar sesión a mano los borradores se conservan, también en la cuenta compartida Escáner.

- `hooks/useFormDraft.ts` guarda lo escrito en `localStorage` 600 ms después de dejar de escribir.
  - Clave: `borrador:<usuario>:<formulario>[:<id>]`.
  - Valor: `{v, at, data}`, con la versión del formulario y la fecha.
  - Al abrir de nuevo aparece el aviso `DraftNotice` («Tiene un borrador de este formulario guardado hace N minutos»), con *Continuar* o *Descartar*.
  - Un borrador de otra versión o de más de 7 días se descarta, con aviso.
  - Se borra al guardar con éxito (`clear()`), con *Descartar* o con el «Descartar» de la confirmación del diálogo (`Dialog.onDiscard`, `useDraftRemover`).
- No se guardan secretos ni archivos (`utils/formDraft.ts`, `stripSecrets`):
  - Quedan fuera los campos cuyo nombre indica contraseña, clave, licencia, token, credencial, código de operador o TOTP, además de `File` y `Blob`.
  - El archivo de la factura del ingreso hay que volver a adjuntarlo.
- Solo cuenta lo que el usuario escribió: el autorrelleno (sede única, fecha de hoy, correo sugerido, costo de la última unidad) no crea un borrador. En una edición cuenta cualquier cambio.
- Cerrar con *Cancelar* conserva el borrador para la próxima vez; es lo que permite salir a crear un dato que falta.
- El hook también avisa al cerrar la pestaña o seguir un enlace con datos sin guardar (`useUnsavedChanges`).
- Aplicado en ingreso a bodega, activo, entrega de puesto, mantenimiento (borrador por equipo de partida), persona, proveedor, consumible y tipo de activo. El tipo de activo deja de guardar borrador cuando se crea dentro del mismo diálogo.
- Pruebas:
  - `utils/formDraft.test.ts` (9) y `hooks/useFormDraft.test.tsx` (10): guardar, restaurar, descartar, caducar, excluir secretos y separar por usuario y por registro.
  - Prueba de navegador nueva en `ui/ingreso.spec.ts`: llenar, recargar, continuar y guardar sin reescribir.
- Comprobado antes de desplegar: tsc, eslint, vitest 102/102, PHPStan sin errores y 133 unitarias.

### Mejora 2, crear persona y área dentro del formulario (2026-11-30, en código, sin desplegar)

- Selectores de persona en la entrega de puesto, la asignación y el mantenimiento (quién lo pide), y de área en la entrega y la asignación:
  - Si no hay coincidencias, aparece «Crear persona «texto»» o «Crear área «texto»».
  - Bajo el campo hay además «Crear persona nueva» o «Crear área nueva».
  - Solo los ve ADMIN_TI: el servidor exige `Roles::ADMIN` para crear personas, edificios, niveles y áreas. El técnico y la cuenta Escáner no los ven.
- **Persona:** `useInlinePersonCreate` abre el mismo `PersonDialog` encima, sin cerrar el de abajo.
  - Lo escrito se parte en nombres y apellidos (`splitFullName`).
  - Valen las reglas de siempre: departamento, cargo, sede dentro del alcance y correo sugerido.
  - Aviso nuevo de posible duplicado (`findNameDuplicates`): misma persona activa con el mismo nombre y primer apellido, sin tildes ni mayúsculas. Desde el selector, el aviso permite elegir la persona existente con «Usar esta persona».
- **Área:** `AreaQuickDialog` (en `useInlineAreaCreate`) pide sede del alcance, edificio, nivel, nombre, tipo y acceso.
  - La sede se propone desde la de la persona o, si la cuenta tiene una sola, esa.
  - Si la sede no tiene edificios o niveles, se escriben ahí mismo y se crean en orden. Un reintento tras un fallo no los duplica.
- Lo creado vuelve elegido en el formulario de abajo, con lo demás intacto.
- La asignación ahora también tiene borrador (`assignment`, por equipo de partida).
- **Pruebas:**
  - `utils/personas.test.ts`.
  - Navegador: `ui/entrega.spec.ts` (cuenta propia `qa_entrega_ti`, sembrada en `sembrar.php`) crea persona y área desde los selectores, entrega y comprueba la sede de la persona, la asignación abierta en el área nueva y el kardex ALTA → ASIGNACION.
- Comprobado: tsc, eslint, vitest 105/105 y los specs cargan con `--list`. El backend no cambió.

- 2026-11-30, ventana (respaldo `inventario_20261130_145001.dmp`, huella idéntica):
  - `ingreso.spec` 6/6 en verde: el acta ya va por el visor.
  - `entrega.spec` falló en los 3 navegadores por los datos de la prueba: el apellido llevaba cifras y el servidor lo rechaza, como corresponde. Ya se corrigió.
  - En la misma revisión se encontró un riesgo real y se corrigió: el envío del alta de persona cruzaba el portal de React y podía enviar también el formulario de la asignación de abajo. `PersonDialog` ahora detiene la propagación.
  - Falta repetir `entrega.spec`.

### Mejora 3, teléfono con código de país y número separados (2026-11-30, en código, sin desplegar)

- **Migración `Version20261130000000`** sobre `INV_PERSONA` e `INV_PROVEEDOR`:
  - Columnas `…_Telefono_Pais` (código de marcación, sin +) y `…_Telefono_Numero` (solo dígitos), con CHECK de formato y de par completo.
  - `…_Telefono_E164`: columna virtual, la calcula la base, con índice para buscar.
  - Los valores existentes se separan con las reglas del dominio. Al 2026-11-30 había 1 teléfono de proveedor (8 cifras) y ninguno de personas.
  - Si un valor no se puede separar, la migración se detiene antes de cambiar nada.
  - La columna vieja se retira. El `down` la recrea a partir del E.164.
- **Dominio `App\Dominio\Telefono`:**
  - Tabla de 39 países con el largo del número de cada uno, la misma que `frontend/src/utils/phone.ts`.
  - `de()` falla con `PHONE_INVALID`; `desdeTexto()` lee texto libre («+502 5555-1234», «(502)…», «00502…», «5555 1234» con Guatemala por defecto).
  - Formatos `e164()` e `internacional()` («+502 5555 1234»).
  - `normalizarCampos()`: país y número viajan juntos, cambiar solo uno da `PHONE_INVALID` y un número vacío borra los dos.
  - Lo usan `Personas` y `Compras`.
- **API:**
  - Personas y proveedores aceptan `…_Telefono_Pais` y `…_Telefono_Numero` y devuelven además `…_Telefono_E164`.
  - `PER_Telefono` y `PRV_Telefono` dejan de existir.
  - `/org/sedes` devuelve `pais_iso`.
- **Active Directory (`Directorio/TelefonoDirectorio`):**
  - Separa el teléfono que llega de AD.
  - Si no encaja en ningún país, guarda los dígitos como número sin recortarlos (si caben en 15) y lo anota en `telefonos_por_revisar` del resumen. Directorio lo muestra como aviso.
- **Frontend:**
  - `PhoneField`: país con bandera, nombre en el idioma de la app y +código; número con teclado telefónico, en grupos de cuatro y con aviso del largo según el país.
  - Personas propone el país de la sede; proveedores, el código más usado entre los proveedores.
  - Fichas, listas y el exporte de proveedores muestran «+502 5555 1234».
  - Los borradores de persona y proveedor pasan a la versión 2: uno viejo se descarta con aviso.
- **Pruebas:**
  - Unitarias `TelefonoTest` (27) y `TelefonoDirectorioTest` (10).
  - Integración `OrganizacionTest::testTelefonoConPaisYNumeroEnPersonasYProveedores`, más `DirectorioTest` y `ConsistencyTest` ajustadas.
  - vitest `utils/phone.test.ts`.
  - Comprobado: PHPStan sin errores, 170 unitarias, tsc, eslint y vitest 110/110.

- 2026-11-30: el usuario prohibió usar la red por cable y la CA corporativa: con cable no se despliega, no se descarga ni se hace push. Los despliegues de las mejoras 2, 3 y 4 esperan a que el equipo esté solo por Wi-Fi.

### Mejora 4, detalle de cada movimiento (2026-11-30, en código, sin desplegar)

- **`GET /inventario/kardex/{evento}`** (roles que leen el inventario, alcance por sede; 404 `KARDEX_EVENT_NOT_FOUND`). Devuelve:
  - `evento`: con nombres.
  - `movimiento`: el movimiento de origen, con tipo, motivo, detalle, nota y fechas. En una devolución es la asignación que se cierra.
  - `autorizado_desde`: la cuenta y la persona dueña, si se autorizó con código de operador.
  - `relacionados`: los demás eventos del mismo documento o del mismo usuario y equipo en esa operación, por ejemplo las licencias liberadas.
  - `acta`: entrega o descargo.
  - Los montos los quita `OcultarCostosListener` para los roles sin costos.
- **Filtros nuevos del kardex:** `usuario` (quién lo registró o la cuenta de origen) y `motivo`.
- **Panel `KardexEventDialog`**, con cinco secciones: Qué pasó, Para qué, Quién, Qué implicó y Documentos.
  - El acta se abre en el visor y solo la ven TI y técnicos, que son quienes pueden generarla.
  - Se abre con clic o Enter en cada evento del historial (`KardexTimeline`) y en cada fila de Trazabilidad.
- **Trazabilidad:** filtros por persona (solo para quien ve personas), equipo, motivo y quién, además de los de tipo y fecha que ya había.
- **Pruebas:**
  - Integración `TrazabilidadTest::testDetalleDeUnEventoConLoQueImplicoAlcanceYCostos`.
  - Navegador: `escaner.spec` ampliada; el técnico abre la devolución hecha con el escáner y ve autorizante, cuenta, motivo, licencia liberada y la hoja de descargo en el visor.
- Los movimientos no tienen adjuntos propios: `INV_EVIDENCIA` existe en el esquema, pero nada la usa. Queda la pregunta al usuario.
- Comprobado: PHPStan, 170 unitarias, tsc, eslint y vitest 110/110.

### Mejora 5, resistencia ante datos inválidos (2026-11-30, en código; falta el sondeo)

- `frontend/src/validation/schemas.ts`: piezas `zod` con los límites del servidor (texto recortado con largo y patrón, correo, dinero de 12 cifras y 2 decimales sin negativos, entero, fecha no futura, selección obligatoria, teléfono por país).
  - Esquemas `personSchema`, `providerSchema`, `assetSchema` y `consumableSchema`, conectados con `zodResolver` en sus diálogos.
  - `receiptRules` del ingreso usa las mismas piezas.
  - Mensajes `validation.*` en es/en/it.
  - Pruebas en `validation/schemas.test.ts`.
- Integración `EntradasBordeTest`: activos (fecha futura, costo negativo o con 3 decimales, serie de 101 caracteres, solo espacios, `<script>`, y una serie de 100 caracteres con Ñ/Ä que sí entra), personas (espacios, emoji, 51 caracteres, correo sin arroba, Zoë Ñúñez sí), proveedores y consumibles (negativos y nombres vacíos).
- Falta la corrida `CONFIRMAR=SI SONDEO=SI bash herramientas/pruebas_produccion.sh` (ventana) y corregir lo que deje en 5xx o acepte siendo inválido.

### Mejora 6, ayudas en pantalla (2026-11-30, en código)

- Cinco guías de módulo nuevas (`PageHelp`): ingreso a bodega (lista, alta y por completar), trazabilidad, consumibles, usuarios y configuración.
  - Tipos de activo y modelos muestran la de catálogos.
  - Cada guía tiene título y 4 pasos en es/en/it.
  - Con esto, todas las pantallas principales del plan tienen ayuda: activos, ingreso, movimientos, trazabilidad, mantenimiento, consumibles, catálogos, usuarios y configuración. De las 35 pantallas con `PageHeader`, 15 la tienen.
- Textos de ayuda nuevos en los campos de esta tanda: teléfono, alta corta de área, filtros de trazabilidad y mensajes de validación.
- `auditoria_ux.cjs` mide ahora `ayuda` (el botón «¿Cómo se hace?», `data-page-help`) en cada pantalla.
- Falta correr la auditoría UX y revisar en teléfono (necesita el sistema desplegado).

### Verificación final del plan (2026-11-30, por Wi-Fi)

- **Despliegue** de las mejoras 2 a 6 (último respaldo `inventario_20261130_205515.dmp`). La migración del teléfono convirtió el único teléfono de proveedor a +502 y 8 dígitos.
- **Backend** (`SONDEO=SI`, 403 pruebas): 9 fallas, todas explicadas.
  - Unas eran efectos del sondeo: sus variantes crean datos y suman correos, auditorías y peticiones.
  - Otras, pruebas desactualizadas: `/me` con `operator_code` y la fecha «futura», que el servidor tolera un día por zona horaria.
  - Repetidas sin sondeo: en verde.
  - El sondeo no dejó 5xx. De sus 24 «aceptados», el único real era un código de etiqueta enorme: ahora el máximo es 60.
- **Navegador:** 147 en verde y 17 fallidas.
  - **Regresión de esta tanda:** zod usaba `new Function` y la CSP lo bloqueaba (error de consola en Firefox). Ahora corre con `z.config({ jitless: true })`.
  - **Pruebas viejas o con errores de la prueba, corregidas y en verde:** los QR (desde el 2026-11-26 llevan la dirección de la ficha), `entrega.spec` (`PER_Persona` ya es hex), `escaner.spec` (con software se muestra «Se liberarán…» y la ficha del técnico es una página).
  - **Siguen abiertas, no son de esta tanda:**
    - `modulos.spec` de AD da `AD_DISABLED` si corre sin la prueba que activa la integración: depende del orden.
    - La toma física en iPhone (`#undefined`) falló una vez en una repetición parcial y pasó en la suite completa.
- **Auditoría UX/UI:** 104 pantallas, escritorio y teléfono (390 px), con `tecnico1`, `compras1`, `auditor1`, `consulta1`, `seguridad1` y `sistema2`.
  - Todas las pantallas principales tienen ayuda. Sin desborde, sin errores de JS ni respuestas de error, sin textos en inglés.
  - Observaciones menores: `/panel` tarda unos 15 s en dejar de mostrar carga; un contraste insuficiente en Configuración (`.css-1lzey6p`); y las entradas ocultas de los selectores de MUI, que la auditoría cuenta como «sin nombre» (falso positivo).
  - `auditoria_ux.cjs` usa ahora las cuentas actuales (variables `CUENTAS` y `SA_USUARIO`) y omite el recorrido de TI si no existe la cuenta temporal `barridoti`.
- **Cuentas de prueba (pedido del usuario):**
  - Las 9 de `app:test-accounts` quedaron con la clave compartida que fijó el responsable y sin MFA: TOTP apagado y excepción de MFA hasta el 2027-02-28.
  - `sa` no se tocó (clave propia y MFA activo).
  - El cambio de MFA se hizo por SQL como dueño del esquema, así que no quedó en la auditoría de la aplicación.
  - Antes del uso real, estas cuentas se desactivan (`docs/PENDIENTES.md`).

### Evidencias por movimiento y velocidad del panel (2026-12-01, desplegado)

Desplegado el 2026-12-01 por Wi-Fi, sin cable: respaldo verificado `inventario_20261201_154821.dmp`, migración `Version20261201000000` aplicada y prueba de humo en verde. `pruebas_produccion.sh --filter 'AdjuntosTest|TrazabilidadTest'`: OK (15 pruebas, 244 aserciones), con la huella idéntica tras restaurar (90 tablas). Lo pendiente quedó en `PLAN_MEJORAS.md` (mejoras 10 a 13) y en `PROMPT_SIGUIENTE_CHAT.md`.

Auditoría UX del 2026-12-01: 62 pantallas, ninguna lenta (más de 4 s; el panel ya no aparece), sin errores de consola, sin desborde en teléfono, sin textos en inglés y todas las pantallas principales con ayuda. Queda un contraste (Configuración). `auditor` y `sysadmin` no se revisaron por el límite de inicios de sesión (429). Las «escrituras bloqueadas» son el `PATCH /me/preferencias` que la auditoría intercepta a propósito.

Pedido del usuario: «los movimientos si deben llevar evidencias, fotos, documentos, mejora la velocidad de los paneles, analiza y valida que funcionalidad conviene optimizar y mejorar».

- **Evidencias:** cada evento del kardex (entrega, préstamo, devolución, transferencia, mantenimiento, baja…) puede llevar sus archivos: foto del equipo, acta firmada escaneada, reporte técnico, factura u otro (catálogo `INV_TIPO_EVIDENCIA`).
  - Migración `Version20261201000000`: `INV_ADJUNTO.KDX_Evento` con FK a `INV_KARDEX`, índice y el CHECK de un solo dueño. La reversa se detiene si ya hay evidencias. El sello encadenado del kardex no cambia, porque el evento no se toca.
  - Es un dueño más del módulo de adjuntos (`TipoDueno::Evento`), con lo que ya tenía: lista blanca, firma del contenido, MinIO, compensación, auditoría y borrado lógico solo para ADMIN_TI.
  - Alcance: el predicado VPD de `INV_ADJUNTO` suma «el evento del kardex es visible», y la política del kardex aplica dentro de la subconsulta.
  - Rutas:
    - `GET /adjuntos/eventos/{id}`, para quien ve la trazabilidad.
    - `POST /adjuntos/eventos/{id}`, para técnicos y TI. Lleva `#[ConCodigoOperador]`, así que el escáner adjunta con el código del técnico.
    - `GET /inventario/kardex/de-movimiento/{mov}/{tipo}` da el evento que dejó una operación: el par movimiento y tipo es único.
  - Pantallas:
    - Sección «Documentos» del detalle del movimiento (Trazabilidad, historial del activo y escáner).
    - Paso final de la entrega, la transferencia y la devolución: «Evidencias (opcional)».
    - En teléfono, el botón «Tomar foto» abre la cámara.
  - `INV_EVIDENCIA` (tabla antigua sin uso) queda como estaba.
  - Prueba: `AdjuntosTest::testEvidenciasDeUnMovimientoConElAlcanceDelEvento`.
- **Velocidad del panel:**
  - Los «15 s» de la auditoría eran un falso positivo: las barras de distribución eran `LinearProgress` (`role="progressbar"`), y la auditoría y los lectores de pantalla las tomaban por algo que carga. Ahora son un gráfico (`role="img"` con su nombre) y la auditoría solo cuenta los indicadores sin valor.
  - El panel muestra al instante los últimos indicadores de la misma cuenta y los refresca detrás.
  - Medido en producción, en caliente: `/stats/dashboard` 65–90 ms, `/productividad/calidad-datos` 67 ms, `/inventario/atencion` 70–100 ms. Tras 11 minutos sin uso siguen en unos 0,1 s. La conexión a Oracle cuesta 50 ms y la preparación de la sesión, 2 ms.
  - De la auditoría: mediana de 161 ms por pantalla y p90 de 547 ms.
- **Comprobado:** PHPStan sin errores, 170 unitarias, tsc, eslint y vitest 115. Falta la ventana: desplegar, correr `AdjuntosTest` y repetir la auditoría UX.

### Pruebas completas y mejoras 10 a 19 (2026-12-02, desplegado y subido en `efb8ad0`)

Pedido del usuario: probar el sistema desde cero en caja blanca, caja negra y lógica, con cuentas creadas en la interfaz, y validar el flujo completo desde el ingreso de un componente hasta su baja; luego implementar las mejoras halladas.

- **Resultados:**
  - Caja blanca: PHPStan sin errores, 181 unitarias del backend, y tsc, eslint y vitest con 127.
  - Integración: 419 pruebas (1 fallo de la prueba, corregido); después, `TareasTest` y `OrganizacionTest` con 17 pruebas en verde.
  - Navegador: 168 bien y 7 mal en la corrida completa, todo diagnosticado. Después, `movil` y `login` en los 5 navegadores (48 en verde) y el **recorrido nuevo** (`qa/e2e/pruebas/recorrido`) 8 de 8, con 6 cuentas creadas en la interfaz.
  - Kardex del equipo del recorrido: RECEPCION → ESPECIFICACION ×3 → CAMBIO_DATOS → ASIGNACION → TRANSFERENCIA → MANTENIMIENTO_ENTRADA/SALIDA → DEVOLUCION → baja aprobada por otro ADMIN_TI.
  - Cada ventana restauró la base con huella idéntica.
- **Implementado** (detalle en PLAN_MEJORAS.md, secciones 14 a 19):
  - Campana y carga de tablas accesibles.
  - Avisos sin duplicar.
  - Alta del empleado desde «Nuevo usuario» por SUPER_ADMIN y ADMIN_SEGURIDAD (decisión del usuario; solo alta).
  - «Paso N de 3» en el primer ingreso.
  - Reglas de contraseña visibles.
  - La guía de pantalla ya no tapa un formulario empezado.
  - «Por completar» en vivo.
  - `TareasTest` contra el programador.
  - Suite con `var/` en un volumen de Docker y límite de memoria.
  - `app:demo-data --registros=N`.
  - Mejora 11 (avisos por umbral) incluida en el mismo commit.
- **Seguridad:** la clave de las cuentas de prueba no está en el repositorio; el recorrido usa una aleatoria por corrida (`RECORRIDO_CLAVE` la fija).
- **Auditoría ECC y verificación final (2026-12-02, noche):**
  - Auditoría de producción con `production-audit` y `security-review`: 80/100, lanzable con salvedades.
    - Sin rutas sin autenticación indebidas, sin FK sin índice, sin tablas sin PK, sin objetos inválidos.
    - VPD en 34 tablas, cabeceras de seguridad completas, SQL parametrizado.
  - Corregido:
    - Versión de fila en el ingreso a bodega (`Version20261203000000`, 412 al editar con versión vieja).
    - Dependencias con avisos: Symfony 8.1 y Twig 3.31 por parche, React Router 7.18.7 y `cross-spawn`. Queda i18next (moderado; el arreglo exige cambiar de versión mayor).
    - El aviso de que una restauración manual corre el migrador antes que la API.
  - Fallas reales que destapó la suite completa, corregidas:
    - El detalle de un evento del historial se cerraba solo cuando llegaba una recarga en vivo.
    - Los filtros «desde/hasta» de Trazabilidad y de los reportes, y los cortes del **cierre mensual**, tomaban días UTC y no los de `ORG_TIMEZONE`. Lo ocurrido de 18:00 a medianoche en Guatemala caía en el día o mes siguiente. Nuevo `Reloj::inicioDiaLocal/finDiaLocal` con `RelojTest`.
  - Resultado:
    - Integración: 425 pruebas en verde (12 de resistencia, aparte).
    - Navegador: 176 bien y 6 mal en la corrida completa (las 3 fallas reales arriba; el resto, pruebas no aisladas o de Firefox). Tras las correcciones, el recorrido 8/8 y escáner, entrega y componentes en verde.
    - Queda inestable `movil.spec` (entrega) en Chromium: la prueba inserta el área directo en la base y la pantalla tiene la lista en caché.
    - Cada ventana restauró la base al estado de antes, con las cuentas de prueba y los datos de muestra del usuario.

### IP real, límite por cuenta e IP, trato de usted, fechas y mejoras de uso (2026-12-08, desplegado; sin commit)
- **IP del usuario:** Caddy toma la IP de la conexión y solo acepta `X-Forwarded-For` de proxies de confianza (`EDGE_TRUSTED_PROXIES`, por defecto `127.0.0.1/32`), así que nadie puede fingir otra IP. **En este servidor todos siguen llegando como `172.19.0.1`**: Docker Desktop oculta la IP del cliente y ninguna configuración de la aplicación lo corrige. Se resuelve con Docker Engine en Linux ([instalación](INSTALACION_CLIENTE.md#ip-real-de-los-usuarios)). El agente de alta disponibilidad informa el motor, y el panel de sa avisa cuando oculta la IP.
- **Límite de intentos por cuenta e IP:** inicio de sesión, código MFA y restablecimiento de clave cuentan por cuenta e IP (`RATE_LIMIT_LOGIN`, 5/minute) y además por IP (`RATE_LIMIT_LOGIN_IP`, 30/minute). Un error de una persona ya no bloquea a toda la oficina detrás de la misma IP. Pruebas: `LimiteInicioSesionTest`.
- **Trato y fechas:** usted en los tres idiomas (en italiano, *Lei*). Fechas en el idioma de la aplicación con un solo formato (`07 dic 2026`, `07 dic 2026, 10:41 p. m.`) en `utils/dates.ts`. Los filtros de fecha de la auditoría usan el selector del sistema y envían el día local con zona: antes la API los leía como UTC y se corrían 6 horas. La instalación de software tomaba la fecha UTC (de noche, el día siguiente); ahora toma la local.
- **Mejoras de uso:**
  - las tarjetas de *Mis tareas* y la paleta de comandos usan los mismos nombres que el menú;
  - campana de avisos en el teléfono;
  - la tarjeta de pendientes no marca «Normal», cada fila se abre con un toque y los conteos coinciden;
  - *Nuevo ingreso* dice qué falta para guardar, y su ruta termina en la página;
  - pestañas desplazables en el teléfono, y en Stock resaltan «Disponibles»;
  - 27 botones de ícono con nombre accesible.
- **Mantenimiento:** se partieron `AssetDetailDialog` (761 → 343 líneas: especificaciones y software aparte), `AssetsPage` (554 → 452: filtros y acciones en lote) y `UserDialog` (539 → 343: alcance y autenticación). `auditoria_ux.cjs` acepta `IDIOMA=en|it` y busca textos que quedaron en otro idioma.
- **Verificado:** backend 198 pruebas unitarias; frontend `tsc`, `eslint` y 135 pruebas de vitest, todo en verde.
- **Desplegado el 2026-12-08**, con respaldo previo verificado, sin migraciones y con la prueba de humo y la de red en verde. En producción, con cuentas inexistentes: la misma cuenta recibe 429 al sexto intento (también escrita con mayúsculas y espacios), y otra cuenta desde la misma IP sigue entrando. El tope por IP no se probó: aquí todos comparten `172.19.0.1` y habría dejado sin entrar a toda la oficina un minuto.
- **Agente de alta disponibilidad:** seguía corriendo el script anterior porque el despliegue no lo recrea si su definición no cambia. Ahora `desplegar.sh` le pasa la huella de `ha/agente.sh` (`HA_AGENTE_HUELLA`) y compose lo recrea cuando el script cambia. Ya informa «Docker Desktop».
- **Clave de recuperación creada:** la configuración cifrada viaja con los respaldos. La clave quedó en un archivo para el dueño del sistema, que la guarda fuera del servidor y borra el archivo.
- **Docker Desktop arranca al iniciar sesión** (`AutoStart`). Falta el inicio de sesión automático de Windows, que decide el dueño del equipo.
- **Cuentas (2026-12-08):** el dueño del sistema pidió la clave de pruebas para sa. Se usó el acceso de emergencia (`app:acceso-emergencia`, queda como EMERGENCY_ACCESS_RESET con motivo y operador) y sa la cambió en su primer ingreso. Después sa eximió a `sistema2` hasta el 06/01/2027. Antes, al automatizar el MFA de `sistema2`, se activó su TOTP sin guardar el secreto; sa lo restableció y quedó sin MFA, como estaba.
- **Listo para Docker Engine en Linux:** `desplegar.sh` da a Oracle (uid 54321) la carpeta `BACKUP_DIR/oracle` (en Linux, sin esto, el respaldo previo al despliegue fallaba; Docker Desktop ignora los dueños). La verificación previa corrige el fin de línea de Windows en `deploy/.env` y `deploy/.env.php`. Los scripts que van al cliente pasan ShellCheck sin avisos, y `.gitattributes` fuerza LF en lo que corre en Linux. No se probó una instalación completa en Ubuntu: es otra copia del sistema y queda para el servidor real.
- **Faltan, de una persona:** instalar en este PC y en los teléfonos la raíz actual de la CA (`backend/caddy-raiz.crt`, huella SHA-256 `D3:4A:20:06…:B1:50`; Windows pide confirmarlo en pantalla); probar la cámara del escáner en un teléfono.

### Despliegue, más capacidad en la API y pruebas en el navegador (2026-12-07, desplegado; sin commit)
- **Desplegado** con respaldo previo verificado: imágenes nuevas (nginx 1.30.7, paquetes del sistema al día), la corrección de la ficha en vivo, rclone 1.76.0 y mc `RELEASE.2026-12-07T07-00-00Z`. La prueba de humo pasa y el esquema no cambió.
- **API, de 4 hilos y 2 CPU a 8 hilos y 4 CPU** (`FRANKENPHP_WORKERS=8`, `cpus: 4.0`, 1,5 GB). Medido con `resistencia.sh`, que ahora acepta `RESISTENCIA_HILOS` y `RESISTENCIA_CPUS`:

  | Configuración | Carga mixta (50 a la vez) | p95 | Lecturas ligeras | 32 documentos |
  |---|---|---|---|---|
  | 4 hilos, 2 CPU (antes) | 43 req/s | 1,46 s | 104 req/s | 3,3 s |
  | 8 hilos, 2 CPU | 35 req/s | 1,10 s | (cortó conexiones) | 5,1 s |
  | **8 hilos, 4 CPU (ahora)** | **61 req/s** | **0,59 s** | **239 req/s** | **1,3 s** |
  | 12 hilos, 4 CPU | 58 req/s | 0,56 s | 177 req/s | 1,5 s |

  Con más hilos el techo pasa a Oracle XE, que la licencia limita a 2 CPU y 2 GB. Oracle tiene sesiones de sobra: usa 94 de 502.
- **Imágenes de terceros:**
  - rclone pasó de 81 vulnerabilidades altas y 8 críticas a 7 altas, y mc de 12 altas a 0;
  - Caddy y Redis ya están en su última imagen; sus 7–8 altas son de OpenSSL de Alpine, que no usan;
  - MinIO no tiene versión más nueva (ver pendientes).
- **Pruebas en el navegador:**
  - recorrido de 6 roles;
  - pérdida o robo con aprobación de otra persona;
  - actualización en vivo entre dos sesiones, con la sesión cerrada a distancia;
  - escáner por código escrito.

  Detalle en pendientes. Lo que encontraron:
  - **Ficha de un equipo:** no mostraba los cambios de otra persona en sus propios datos (hostname, estado…). Corregido en `AssetsPage.tsx`, que vuelve a leer el equipo abierto con cada aviso.
  - **Certificado:** la CA de Caddy se regeneró el 2026-12-01, y este PC confía en la raíz anterior.
- **Alta disponibilidad (hecho el mismo día, desplegado):** el administrador del sistema elige en Configuración → Alta disponibilidad de 1 a 4 copias de la API y del frontend en el mismo servidor; las aplica el contenedor `ha_agente` (ver [arquitectura](ARQUITECTURA.md), «Alta disponibilidad»). El hub de avisos en vivo pasó a su propio contenedor `mercure`. Probado con dos copias: 240 de 240 peticiones respondieron 200 mientras se mataba una copia de la API y una del frontend, y el agente levantó de nuevo las que faltaban. Quedó en 1 copia: la elección es de sa. Falta la fase 2, el servidor en espera en otro equipo.
- **Recomendación de alta disponibilidad, por costo:**
  1. **VM con alta disponibilidad del hipervisor** (Proxmox o VMware con almacenamiento compartido): si cae el servidor físico, la VM arranca en otro en minutos, sin tocar la aplicación.
  2. **Dos réplicas de la API detrás de Caddy:** requiere sacar el hub de avisos en vivo (Mercure, hoy `transport local` dentro de la API) a su propio contenedor. Evita cortes en los despliegues y si se cae un proceso de PHP.
  3. **Base sin punto único de falla:** Oracle Standard o Enterprise con Data Guard en un segundo servidor. Implica licencia y solo se justifica si el sistema es crítico para la operación.

### Instalación en un comando, volúmenes protegidos, recuperación en otro servidor y calidad (2026-12-07, desplegado el mismo día; sin commit)
- **`instalacion.sh instalar [nombre]`:** instalación guiada con pocas preguntas, cada una con una respuesta propuesta:
  - IP detectada por la puerta de enlace;
  - nombre DNS opcional, y la IP entra siempre;
  - empresa, zona horaria y correo;
  - carpeta de respaldos, junto a la de instalación;
  - réplica, que no se crea sola;
  - clave de recuperación.

  Después corre generar_env, sitio, verificar, desplegar y certificado (`certificado-raiz.crt`). Muestra la contraseña temporal de `sa`. Sin terminal, toma las respuestas de las variables `IP`, `NOMBRE`, `EMPRESA`, `ZONA`, `CORREO`, `RESPALDOS`, `REPLICA` y `CLAVE_RECUPERACION`. Se puede repetir.
- **Recuperación:**
  - `clave-recuperacion` crea un par RSA 3072. La privada va cifrada con la clave del cliente en `BACKUP_DIR/configuracion/recuperacion.key`, y la pública queda en `deploy/recuperacion.pub`.
  - `guardar-config` corre al final de cada despliegue. Cifra con AES-256 y una clave aleatoria envuelta con RSA-OAEP: `.env`, `.env.php`, `rclone.conf`, `VERSION` y la CA privada de Caddy. Guarda las 30 últimas.
  - La réplica no poda `configuracion/**`.
- **`recuperar <carpeta> [nombres]`:** sirve con la réplica, con BACKUP_DIR o con una exportación, que ahora tiene la misma forma (`oracle/`, `minio/`, `configuracion/`). Hace todo esto:
  - descifra la configuración y exige un paquete de la misma versión o posterior;
  - ajusta BACKUP_DIR, la réplica y la IP;
  - copia el dmp y los adjuntos;
  - restaura la CA en `inventario_caddy_data`, así los equipos no reinstalan el certificado;
  - corre desplegar, luego `restaurar <dmp>`, luego `restaurar-adjuntos`.
- **`mantener`:**
  - revisa la salud de los contenedores, la edad del último respaldo, la configuración cifrada y el disco;
  - borra solo imágenes huérfanas y versiones de `inventario-*` que no son ni la actual ni la anterior.
- **Compose y despliegue:**
  - Los cinco volúmenes pasan a `external: true`: `compose down -v` no los borra. `desplegar.sh` los crea si faltan, y en producción ya existen con esos nombres.
  - El puerto 80 se puede cerrar con `HTTP_ESCUCHA=127.0.0.1`. Hoy solo responde 308 hacia https, y las cookies son Secure con HSTS.
- **Probado:**
  - `compose config -q` pasa;
  - `mantener` sobre producción: 10 contenedores sanos, respaldo de 19 minutos, un aviso por no tener clave de recuperación;
  - en el scratchpad, con un docker falso, la ida y vuelta clave → configuración cifrada → recuperar: una clave equivocada se rechaza, `.env.php` sale idéntico y la IP se ajusta;
  - `fijar_env` con «& |» en el valor.
- **Validado con Oracle real (2026-12-07, excepción autorizada por el usuario):** Oracle XE temporal en una red interna sin salida, borrado al terminar; producción no se tocó. Se repitió el orden de `recuperar`: migrador sobre base vacía, `restaurar_db.sh` con `inventario_20261207_143946.dmp` y migrador otra vez.
  - `restaurar_db.sh` sale con código 0. Los 12 avisos son esperables: ORA-31684 y ORA-39111 de los 3 paquetes y `TRG_SIN_VACIAR`, que el migrador ya había creado.
  - Hay 0 objetos inválidos y las 97 tablas tienen exactamente las filas del log del respaldo (678).
  - Al restaurar se pierden las 39 políticas VPD y el migrador las repone. `--verificar` queda completo, y la estructura (objetos, VPD, disparadores, 379 permisos de la app) es idéntica a producción.
  - El secreto TOTP restaurado descifra con la `FIELD_ENCRYPTION_KEY` de la configuración y se rechaza con otra clave.
  - Probado con un compose mínimo: un segundo `up -d` vuelve a correr el migrador antes que la API.
  - Shellcheck limpio: se corrigieron 6 `grep -q` en tuberías, que con `pipefail` podían dar falsos negativos.
  - Sin probar con datos reales: la máquina nueva completa (Docker recién instalado). La restauración de adjuntos en un MinIO vacío se probó con datos sintéticos: llegan idénticos por SHA-256, cifrados y sin duplicarse al repetir.
- **Calidad (seguridad, rendimiento y pruebas), 2026-12-07:**
  - Trivy sobre las imágenes de producción encontró 6 HIGH en php (pam, zlib, zstd del sistema base) y 4 CRITICAL y 2 HIGH en el frontend (nginx 1.30.6). Corregido:
    - nginx `1.30.7-alpine`;
    - `apt-get upgrade` en la etapa final de php;
    - `--pull` al construir.
    Las imágenes candidatas dan 0 HIGH y 0 CRITICAL.
  - `publicar_version.sh` ya no publica una versión con HIGH o CRITICAL corregibles: lo verifica Trivy, y se puede saltar con `SIN_ESCANEO=SI`.
  - `composer audit` está limpio. `npm audit --omit=dev` da 1 moderada, i18next < 26.3.4, que pide un cambio de versión mayor; queda en pendientes.
  - Las cabeceras de producción están verificadas: CSP, HSTS con preload, `X-Frame-Options`, COOP/CORP y `no-store` en la API. Además, `/metrics` y `/health/full` dan 403 en el borde, y TLS 1.0 y 1.1 se rechazan (solo TLS 1.2 y 1.3).
  - Se corrigieron fallas latentes en los scripts:
    - `head` con `pipefail` podía abortar `generar_env.sh` con SIGPIPE (141);
    - la huella del certificado detenía `instalar`;
    - `fijar_env` no escapaba `\ | &`.
  - La clave de recuperación usa PBKDF2-SHA256 con 600 000 iteraciones, y cada configuración guardada lleva su SHA-256 dentro del sobre RSA. `recuperar` descarta una copia alterada y usa la anterior.
  - Las 4 pruebas que fallaban eran dependencias de orden entre pruebas: la base de pruebas se migra `--sin-datos` y 3 pruebas suponían el tipo «Asignación» y el método `SERIAL` creados por otra. Se agregaron `Inventario::movementType()` y `activationMethod()`, que los crean si faltan.
  - Resultados:
    - backend: 429 pruebas y 3960 aserciones en verde, con 12 omitidas por servicios opcionales (Redis, MinIO de pruebas o URL de resistencia según la suite);
    - frontend: 127 pruebas;
    - PHPStan nivel 8 sin errores;
    - migraciones sobre base vacía: OK.
  - Resistencia, en verde corrida sola:
    - 400 peticiones con 50 simultáneas: 72–100 req/s, p95 580–590 ms y 0 errores 5xx;
    - directorio, salud y métricas: 211 req/s con p95 153 ms;
    - 32 documentos simultáneos: p95 1,4 s.
    La primera corrida falló solo porque iba a la par con la suite completa sobre el mismo Docker: 118 conexiones cortadas a los 2,7 s, sin un solo 5xx.
  - Registro de Caddy de producción, 7 días:
    - `/me` tiene p50 7 ms y p95 43 ms;
    - `/core/activos` tiene p50 38 ms y p95 69 ms;
    - los 92 «502» son todos del 2026-12-02 de 23:21 a 00:02, durante un redespliegue de la API, y no se repitieron;
    - las esperas de 10 s en `gov/alerts`, `gov/config` y `login/refresh` caen en esa misma ventana.
- **Pendiente del usuario:** crear la clave de recuperación de producción (`bash herramientas/instalacion.sh clave-recuperacion`, en una terminal).

### Red, verificación previa, respaldos para llevar y MinIO de consulta (2026-12-04, en código; desplegar.sh sin correr)
- `herramientas/instalacion.sh`:
  - `verificar` corre al inicio de `desplegar.sh` y no deja seguir con errores. Revisa secretos, nombres de DOMAIN/CORS/FRONTEND_BASE_URL/TLS_DEFAULT_SNI, IP del equipo y DNS, puertos 80/443, BACKUP_DIR y réplica, memoria y CPU, y arranque automático de Docker.
  - `sitio` deja coherentes de una vez los nombres de entrada. Con IP, TLS_DEFAULT_SNI = la IP, porque por IP el navegador no envía nombre.
  - `red` corre al final del despliegue: entra por cada nombre y valida el certificado con openssl contra la raíz de Caddy (el curl de Git Bash usa Schannel y no acepta --cacert).
  - `certificado`, `exportar <carpeta>` (respaldo verificado + adjuntos + sumas + LEEME), `restaurar-adjuntos`, `minio ver|descargar` y `minio consola`.
- Usuario de MinIO de solo lectura (`MINIO_CONSULTA_USER`, política `inventario-consulta` = s3:Get*/s3:List*), creado por `minio_init`. Se probó: lista con mc y no puede subir. La consola del fork pgsty solo funciona con la cuenta raíz (la sesión STS de otros usuarios recibe 403 en todo), así que la consola completa queda detrás de `CONFIRMAR=SI`, solo en 127.0.0.1 y por 60 minutos.
- `desplegar.sh restaurar <archivo>` respalda antes y luego restaura.
- Probado:
  - la verificación sobre producción y sobre una instalación falsa detecta el dominio de ejemplo, CORS incoherente, el puerto ocupado y la réplica ausente;
  - `exportar` funciona con sumas correctas.
- **Hallazgos en producción** (avisos, no errores):
  - `DOMAIN`/`FRONTEND_BASE_URL` = 192.168.7.105 (Wi-Fi), pero hoy el equipo tiene 10.0.7.126 (cable) y el Wi-Fi apagado: desde la red no se entra por esa IP.
  - Docker Desktop tiene `AutoStart: false`: tras un reinicio el sistema queda caído.

### Versiones instalables sin código (2026-12-04)
- `herramientas/publicar_version.sh <x.y.z>` construye `inventario-php:<x.y.z>` e `inventario-frontend:<x.y.z>` desde un commit limpio, revisa que no lleven pruebas ni fuentes, y arma `dist/inventario-<x.y.z>.tar.gz` (imágenes, compose, scripts, `LEEME.md` = `docs/INSTALACION_CLIENTE.md`, `SHA256SUMS`). Con `REGISTRO` y `SUBIR=SI` también las sube a un registro privado.
- `desplegar.sh` reconoce el paquete (no hay `docker/Dockerfile`): carga o baja las imágenes de `VERSION` y fija `IMAGEN_PHP`/`IMAGEN_FRONTEND` en `deploy/.env`. Nuevos `preparar` (solo paquete) y `restaurar <archivo>` (respalda antes).
- `docker-compose.yml`: imágenes por `IMAGEN_PHP`/`IMAGEN_FRONTEND` (por defecto las `:latest` de siempre) y sin bloque `build` del frontend: lo construye `desplegar.sh`. En producción resuelve las mismas imágenes.
- Documentos: `PUBLICAR_VERSION.md`, `INSTALACION_CLIENTE.md`, `VERSIONES.md`.

### Marca configurable por el SUPER_ADMIN (2026-12-03, desplegado el 2026-12-04)

Pedido del usuario: que nada del cliente quede escrito en el código; el sistema se vende y el SUPER_ADMIN configura lo que va a las plantillas.

- *Configuración › Identidad* tiene «Nombre del sistema» (`SYS_Nombre_Sistema`, migración `Version20261204000000`; vacío: «Inventario TI»). Con el nombre de la empresa forma la firma (`App\Dominio\Marca`, leída en cada uso por `MarcaActual`).
- La usan: el pie de los 27 correos (`firma_sistema`), el prefijo del asunto («[Inventario TI] …»), el correo de prueba de la cuenta de servicio, la entrada de la app autenticadora (salvo que `TWO_FACTOR_ISSUER` la fije), el nombre del remitente (salvo el de la cuenta de servicio o `SMTP_FROM_NAME`) y el título de la pestaña.
- Una contraseña con una palabra del nombre de la empresa o del sistema se rechaza (`contains_blocked_word`), sin listas escritas a mano.
- Valores por defecto genéricos en `Ajustes`, `api/.env`, `docker-compose.yml` y los scripts de MinIO. `SMTP_FROM_NAME` quedó comentado en `deploy/.env`. `S3_BUCKET` de producción pasó de `lombardi-adjuntos` a `inventario-adjuntos` el 2026-12-04 con `herramientas/migrar_bucket.sh` (pedido del usuario; respaldo `inventario_20261204_152106.dmp`; el bucket anterior estaba vacío: 0 objetos, 0 registros). El script copia, compara el SHA-256 de cada archivo con `app:adjuntos:cambiar-bucket` y solo entonces apunta los registros, auditado; el bucket anterior queda de solo lectura (`S3_BUCKET_ANTERIOR`) para los respaldos viejos. Probado contra un MinIO desechable: la política se reemplaza, la API lee el anterior y no escribe en él.
- Pruebas: `MarcaTest` (4) y los asuntos de `CorreoTest`, `DirectorioTest` y `TareasTest` calculados desde la marca. PHPStan sin errores, 189 unitarias, `lint:container`, tsc, eslint y vitest 127 en verde. Falta desplegar y la prueba de integración del correo en una ventana.

## Lo que queda pendiente

00. **De la tanda del 2026-12-02:**
    - Sección 19 del plan: kardex por dato al completar una unidad, y la política de `ALR_NOTIFICATION` que no viaja en el respaldo.
    - Suite masiva final.
    - `resistencia.sh` y la auditoría UX.
    - Antes del uso real, desactivar o cambiar la clave de las cuentas de prueba.

0. **Plan de mejoras de la auditoría del 2026-11-27** (72/100, lanzable con salvedades): borradores, crear persona y área dentro del formulario, teléfono con código de país, detalle de cada movimiento en la trazabilidad, resistencia ante datos inválidos y ayudas en pantalla. Problema, solución y aceptación de cada una en PLAN_MEJORAS.md. El DNS de `inventario.lombardi.group` sigue pendiente ([DNS_ACTIVE_DIRECTORY.md](DNS_ACTIVE_DIRECTORY.md)).

1. **Ingreso a bodega:** hecho, validado y subido. Queda una prueba de navegador que entre como técnico y compruebe que ve la lista de archivos sin poder abrirlos.
2. **Autorrelleno en el resto de formularios:** hecho en código el 2026-11-25, con comprobaciones estáticas en verde (tsc, eslint, vitest, PHPStan 8). Falta desplegarlo y validarlo. Las reglas puras están en `frontend/src/utils/autofill.ts`, con sus pruebas.
   - Personas: el correo sale como `nombre.apellido@dominio`, con el dominio más usado entre las personas registradas, sin tildes ni ñ, y si ya existe se agrega la inicial del segundo apellido o un número. Si se elige primero el cargo, el departamento es aquel donde más se repite, y con él llega el jefe.
   - Consumibles: la unidad, el mínimo (la mediana) y la bodega salen de los consumibles de la misma categoría.
   - Proveedores: no hay fuente pública gratuita del NIT, porque la consulta de la SAT pide credenciales. El NIT se normaliza y se avisa si ya lo tiene otro proveedor.
   - Mantenimiento: las fechas y el técnico ya los ponía el servidor. Ahora se sugieren el tipo «Correctivo» y la moneda del equipo, y al cerrar, el costo total es la suma de los detalles cargados en ese momento.
   - Ingreso: al elegir un proveedor, la moneda y la sede salen de su último ingreso (`GET /goods-receipts/form-context/suppliers/{id}`, con su prueba en `GoodsReceiptFlowTest`).
   - Bajas: pérdida o robo llevan a «No recuperado», y garantía o fin de arrendamiento a «Devolución al proveedor».
   - Tomas y préstamos no cambian: la sede única ya se prellena y el préstamo ya propone 7 días.
3. **Pruebas de navegador de lo nuevo:** escritas el 2026-11-25 y sin correr todavía.
   - `ui/componentes.spec.ts`: componente con modelo nuevo desde la ficha del equipo, con una sola escritura al servidor. Usa su propia cuenta `qa_componentes_ti`, sembrada en `sembrar.php`.
   - `ui/ingreso.spec.ts`: Compras adjunta una foto, el técnico ve el archivo, el proveedor y el aviso, pero no el botón de descarga, y Compras sí lo descarga.
   - Las dos cargan con `playwright test --list`.
4. **Toma física en Firefox:** el 409 de una lectura no volvió a salir en las dos últimas corridas, y `qr.spec` muestra el cuerpo de la respuesta si reaparece. Hay que observarlo.

## Qué conviene mejorar

| Prioridad | Mejora | Por qué |
|---|---|---|
| ~~Alta~~ Hecho en código | Registrar el componente en una sola operación del servidor (modelo nuevo + activo + valores de fábrica) | `POST /core/activos` acepta `nuevo_modelo` y `recordar_valores_fabrica` en la misma transacción. Si el alta falla, no queda el modelo. Reutiliza el modelo de igual nombre en la marca y no pisa los valores de fábrica que ya existen (prueba en `ActivosTest`). Falta desplegar |
| ~~Alta~~ Hecho en código | Que el tipo de componente creado desde el selector reciba una categoría contable | Hereda la categoría que tiene en ese momento el tipo que se edita. Si se crea antes de elegir la categoría, queda sin ella y hay que asignarla en el catálogo. Falta desplegar |
| Media | Mover los valores de fábrica del modelo de `/goods-receipts/catalog/models/{id}/spec-defaults` a `/cat/modelos/{id}/especificaciones` | Hoy viven bajo ingresos solo por historia; el catálogo y el alta los usan igual |
| Media | Mostrar en el alta qué se tomó de la última compra («Costo y garantía de la última unidad, 12/11/2026») | El usuario ve de dónde salió el dato y lo corrige si no aplica |
| Media | Revisión visual de las pantallas con capturas a 3 anchos, por rol | Lo sobrepuesto se detectó por aviso del usuario, no por una prueba |
| Baja | Ventanas de validación más cortas (hoy de 10 a 25 minutos) | Correr solo los specs que tocan lo cambiado y dejar la suite masiva para el final, como ya se acordó |

## Para retomar

Copiar en una conversación nueva:

```text
Proyecto Inventario TI (C:\sis-inventario-ti\SW-INV-TI-PHP). Lee CLAUDE.md, docs/ESTADO.md, docs/PENDIENTES.md y la memoria «fase12-concurrencia-optimista». Respeta las reglas de siempre: solo Docker, Wi-Fi sin cable para descargas o push (el push lo autoricé aunque haya cable), git como J4GS10 sin coautores, secretos sin imprimir, producción como único entorno, cada ventana de producción con mi confirmación y la suite masiva una sola vez al final.

Sigue con «Lo que queda pendiente» de docs/ESTADO.md, en orden:
1. Revisa con git log que GitHub tenga lo último; si queda algo local, dime antes de subirlo.
2. Autorrelleno en el resto de formularios: el usuario debe escribir lo mínimo. Analiza cada formulario, propone qué se deduce y de dónde, e impleméntalo.
3. Las dos mejoras de prioridad alta de «Qué conviene mejorar».
4. Pruebas de navegador del componente en un paso y del ingreso visto como técnico.
Al terminar cada punto, actualiza docs/ESTADO.md y la memoria, y dame un resumen antes de cada ventana y antes del push.
```
