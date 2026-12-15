# Fase D: unir duplicados y calidad de datos

Corte del 2026-12-10. Las fases A (orígenes del ingreso y orden de compra), B (sin duplicados desde Oracle) y C (red, IMEI y extensiones) están desplegadas; el detalle está en [estado](ESTADO.md). Las fases A y B evitan duplicados **nuevos**; la D permite unir los que **ya existen** o se confirmaron por error, y avisa de lo que falta por ordenar.

## Decisiones tomadas

| Tema | Decisión |
|---|---|
| Vista previa | Antes de unir se muestra un resumen de los registros afectados y cómo quedan. Sin confirmarlo no se une nada |
| Quién une | Compras: proveedores. ADMIN_TI: marcas, modelos, catálogo técnico y personas |
| Calidad de datos | Una pantalla para el responsable de cada catálogo y un apartado en el resumen semanal |
| Hostname | Único en Oracle (`UIX_ACTIVO_HOSTNAME_VIGENTE`). Todo cambio queda en el kardex, también al entregar el equipo, y se puede intercambiar entre dos equipos | Nada |
| Personas | Únicas por correo corporativo, código de empleado (por país) y DPI/DNI. El documento completo solo lo ve ADMIN_TI y cada consulta queda en la auditoría |
| Órdenes de compra | No se gestionan en el sistema; solo se guarda su código en el ingreso |
| Doble clic | Resuelto antes de esta fase (clave de idempotencia en el cliente y el servidor). No hay nada que hacer |

Reglas que ya existen y se mantienen: unir mueve registros de todas las sedes, así que exige alcance global; el registro absorbido queda inactivo y apunta al destino, no se borra; la unión queda en la auditoría como `CATALOG_MERGE`.

## Qué existe y qué falta

| Pieza | Hoy | Falta |
|---|---|---|
| Marcas y catálogos genéricos | Unir con vista previa (`CatalogoGenerico::previaFusion` y `fusionar`). Muestra los modelos gemelos que se unirán y las series o modelos que lo impiden | Nada |
| Catálogo técnico | Unir con vista previa de activos y modelos (`ComponentCatalog::mergePreview` y `merge`) | Nada |
| Modelos | Unir dos de la misma marca y del mismo tipo de activo (`RecordMerge`, `cat/modelos/{id}/merge/{into}`) | Nada |
| Proveedores | Unir, para Compras (`RecordMerge`, `compras/proveedores/{id}/merge/{into}`) | Nada |
| Personas | Unir, para ADMIN_TI con todas las sedes (`PersonMerge`, `org/personas/{id}/merge/{into}`), y cambio de país (`CountryChange`, `org/personas/{id}/country-change`) | Nada |
| Calidad de datos | Pantalla por responsable (`GET /data-quality`), con un solo criterio, `NameSimilarity`, el mismo del alta; la tarjeta del panel dice cuántos hay y lleva a ella | Nada |
| Resumen semanal | Avisos abiertos y, para quien puede corregirlos, lo pendiente de calidad de datos | Nada |
| Hostname | Único en Oracle (`UIX_ACTIVO_HOSTNAME_VIGENTE`). Al editar el activo o completarlo tras un ingreso, el cambio queda en el kardex | **Al entregar un equipo, el hostname cambia sin dejar rastro en el kardex** (`Movimientos.php`, «Cambio opcional de hostname»). Corregirlo y agregar el intercambio |

### Qué mueve cada unión

Llaves foráneas en producción, leídas el 2026-12-10:

- **Proveedor:** `INV_ACTIVO.PRV_Proveedor`, `INV_LICENCIA.LIC_Proveedor`, `PUR_GOODS_RECEIPT.GRC_PRV_SUPPLIER`.
- **Modelo:** `INV_ACTIVO.MOD_Modelo`, `INV_CONSUMIBLE_COMPATIBLE.MOD_Modelo`, `PUR_GOODS_RECEIPT_LINE.GRL_MOD_MODEL`, `CAT_MODEL_SPECIFICATION.MSP_MOD_MODEL`.
- **Persona:** `INV_MOVIMIENTO`, `INV_MOVIMIENTO_CONSUMIBLE`, `INV_INSTALACION`, `INV_USUARIO` (todas por `PER_Persona`), `INV_MANTENIMIENTO.PER_Persona_Solicita`, `INV_ACTIVO.ACT_Responsable` e `INV_PERSONA.PER_Jefe`.
- **Kardex:** guarda la persona de origen y de destino sin llave foránea. No se modifica nunca; la ficha del destino debe mostrar también el historial del registro absorbido.

`INV_PROVEEDOR` e `INV_MODELO` guardan qué registro las absorbió y cuándo (`Version20261218000000`). `INV_PERSONA`, desde `Version20261219000000`.

### Cuidados

- **Choques al mover:** el destino puede tener ya la misma fila (valor de fábrica de un modelo, consumible compatible). Se conserva la del destino y la vista previa lo dice.
- **Modelos de distinto tipo de activo:** no se unen.
- **Datos únicos del absorbido:** los índices de código de empleado, documento y correo de la persona no distinguen activos de inactivos. Para pasar un dato al destino, antes se quita del absorbido, y la auditoría guarda cuál era (el documento, enmascarado).
- **Active Directory:** la sincronización no debe volver a crear ni reactivar a la persona absorbida; revisar `PER_AD_GUID`, que es único.
- **Meses cerrados:** la foto contable no cambia al unir.
- **Dos uniones cruzadas a la vez:** bloquear siempre en el mismo orden, como `ComponentCatalog::merge`.

## Decisiones del 2026-12-10

Las siete preguntas abiertas de esta fase, respondidas por el usuario:

1. **Una unión no se deshace.** Vista previa, confirmación explícita y auditoría con el detalle de lo movido.
2. **Datos distintos:** quedan los del destino, sus vacíos se completan con los del absorbido y, donde los dos tienen un valor distinto, la vista previa permite elegir campo por campo.
3. **Dos personas con cuenta:** la unión desactiva la cuenta del duplicado y cierra sus sesiones, con la misma regla que la salida de una persona (`SalidaDePersona::puedeDesactivarEnSalida`): nunca la propia, ni la del último SUPER_ADMIN, ni una de seguridad o auditoría. Si solo una está activa, se conserva esa. Oracle admite una cuenta por persona (`INV_USUARIO.PER_Persona` es único).
4. **Personas en dos países:** quien deja de ser empleado en Guatemala y sigue trabajando desde Ecuador es la misma persona, con una sola ficha.
   - La ficha tiene historial laboral (país, código de empleado, inicio y fin) y un documento de identidad por país. La acción «Cambio de país» cierra una relación y abre la otra.
   - Solo se impide unir a dos personas con documentos distintos del mismo país.
   - Sus equipos se resuelven uno por uno: el país de origen sigue como dueño, o se trasladan a la sede del otro país.
   - El traslado da un reporte con el costo de compra, los custodios que tuvo el equipo, la depreciación y el valor neto. Con él, las sedes acuerdan el precio: valor neto, costo inicial u otro monto. El precio acordado queda guardado en el sistema, en el kardex y en el historial del equipo.
5. **Calidad de datos:** Compras ve los proveedores; ADMIN_TI, el resto; los técnicos, en sus sedes, los equipos sin serie o características, las IP fuera de rango y las extensiones sin aparato.
6. **Pares que son distintos:** un botón «Son distintos» los aparta para todos y guarda quién y cuándo. Una lista de descartados permite volver a mostrarlos, y reaparecen si cambia uno de los nombres.
7. **Intercambio de hostname:** ADMIN_TI y técnicos, entre dos equipos en servicio de sus sedes, sin aprobación. El sistema solo administra el nombre y guarda su historial; no tiene relación con Active Directory.

## Orden propuesto

1. Hostname: rastro en la entrega e intercambio. **Hecho el 2026-12-10.**
2. Modelos y proveedores: migración, unir y vista previa; vista previa del catálogo técnico y de los choques de marcas. **Hecho el 2026-12-10.** Un solo diálogo para todas las uniones (`components/MergeDialog.tsx`).
3. Personas: historial laboral, documento por país, unir, cambio de país y traslado de equipos con su reporte. **Programado el 2026-12-11 y validado por la interfaz el 2026-12-14, sin desplegar** (ver [Personas](#personas) y el [traspaso](TRASPASO_LINUX.md)).
4. Pantalla de calidad de datos y apartado del resumen semanal. **Hecho el 2026-12-15, sin desplegar** (`/calidad-datos`, `App\DataQuality`, `CAT_DISTINCT_PAIR`; migración `Version20261223000000`). Compras la ve solo con alcance global: unir mueve registros de todas las sedes.
5. Suite completa una vez, documentación, commit y despliegue.

## Personas

Programado el 2026-12-11; recorrido en el navegador como usuario común el 2026-12-14 (unir y cambio de país con precio acordado, en verde). Falta la suite de integración completa y desplegarlo (trae las migraciones `Version20261219000000`, `Version20261219100000` y `Version20261220000000`, que solo agregan).

**Unir** («Unir con otra persona», en el menú de cada fila de Personas):

- La persona absorbida queda inactiva, sale de las listas y no se puede editar ni reactivar (`PERSON_MERGED`). Su ficha lleva a la de quien quedó, que muestra el historial de las dos.
- Impiden la unión: documentos distintos del mismo país, la misma licencia asignada a las dos y una cuenta que quien une no puede tocar (la propia, o una de seguridad o auditoría).
- Si una de las dos tiene cuenta, la unión no elige el correo: queda el de la cuenta que se conserva.
- El correo acompaña a la cuenta de Active Directory. Si la sincronización encuentra la cuenta de un duplicado ya unido, se la asigna a la persona que quedó o la omite: nunca lo vuelve a crear ni lo reactiva.

**Cambio de país** (en la ficha, solo si quien opera tiene sedes en otro país):

- La relación vigente pasa a `ORG_PREVIOUS_EMPLOYMENT` con su código y su documento, y termina el día antes de que empiece la nueva. La fecha de inicio no puede ser futura.
- Cada equipo se queda en el país de origen, salvo que se marque. Los marcados pasan a un área de la nueva sede con una transferencia normal: movimiento, kardex y aviso por correo.
- El informe de traslado (`GET /accounting/transfer-report`, PDF, para ADMIN_TI y auditor) trae costo, depreciación, valor neto, custodios y los traslados anteriores del equipo.
- Cada equipo marcado exige su precio acordado: valor neto, costo de compra u otro monto (`TRANSFER_PRICE_REQUIRED`, `TRANSFER_PRICE_AMOUNT_REQUIRED`). Un equipo que ya es del nuevo país no lo pide.
- El precio queda en `FIN_ASSET_TRANSFER` (migración `Version20261219100000`), con el costo y el valor neto de ese día, la sede de origen y la de destino, quién lo registró y la moneda. Oracle impide corregirlo o borrarlo (`TRG_FIN_ASSET_TRANSFER_FIXED`): un precio mal acordado se corrige con otro traslado.
- También queda en el kardex de la transferencia (costo, moneda y base del precio), en la auditoría del cambio de país y en la ficha del equipo, pestaña «Valor contable», en «Traslados entre países». Los técnicos y quien solo consulta no ven los montos.
- El costo de compra del activo no cambia: la depreciación sigue sobre el costo original.

**Equipo que pasa a otro país sin que la persona cambie de país** (2026-12-15). Ejemplo: un empleado de GT pasa a trabajar
para PE y se lleva sus equipos; o alguien de PE recibe un equipo de GT.

- Pasar un equipo a una sede de otro país es un traspaso entre empresas. La sede que entrega y la que recibe acuerdan el
  precio: **valor neto** (lo ya depreciado), **costo de compra** (el total), **otro monto** o **sin cargo** (`NO_CHARGE`:
  la sede que entrega lo dona; queda en cero, en la moneda de los libros).
- Se registra en el cambio de país de la persona o al **asignar o transferir** el equipo a alguien de un área de otro país:
  el diálogo muestra el precio y el informe de traslado (`CustodiaEntrePaises`, campo `transfer_price`). Queda en
  `FIN_ASSET_TRANSFER`, en el kardex y en la pestaña «Valor contable».
- Solo ADMIN_TI acuerda el precio. El técnico, que no ve montos, recibe `CROSS_COUNTRY_NEEDS_AGREED_PRICE` y el aviso de que
  lo registra administración.
- Nada más mueve un equipo a otro país sin precio: ni la edición de la sede, ni la instalación en un área, ni la devolución
  (que además se queda en la sede del equipo, `AREA_NOT_IN_SEDE`). Dentro del mismo país el cambio de sede es libre.
- Los consumibles con existencia no cambian de país (`CONSUMABLE_STOCK_CANNOT_CHANGE_COUNTRY`): salen con una salida en su
  sede y entran con un ingreso, a su costo, en la otra.

**Correo de quien tiene cuenta** (corrección de seguridad del 2026-12-11):

- El correo de una persona con cuenta es el destino de los enlaces de recuperación de contraseña y de los códigos de verificación. Quien lleva el padrón de empleados ya no lo cambia (`PERSON_EMAIL_BELONGS_TO_ACCOUNT`): lo cambia quien administra las cuentas, en «Usuarios y accesos». Al cambiarlo se invalidan los enlaces de recuperación pendientes y queda en la auditoría.
- Si la persona se sincroniza desde Active Directory, el correo viene del directorio (`PERSON_EMAIL_FROM_DIRECTORY`).
- En «Empleados», el correo de esas personas se muestra sin poder editarlo, con la explicación de quién lo cambia.
- Límite conocido: un administrador del sistema no cambia su propio correo; lo hace otro administrador del sistema.

## Estado de partida

Validación del 2026-12-10 sobre lo desplegado:

| Comprobación | Resultado |
|---|---|
| PHPStan nivel 8, tsc y eslint | Sin errores |
| Unitarias del backend | 267 en verde |
| Frontend (vitest) | 165 en verde |
| Integración contra Oracle 21c, en cuatro grupos | 304 en verde |
| Producción | `/health` 200, contenedores sanos, sin objetos inválidos ni llaves deshabilitadas, sin errores en los registros |
| Suite de navegador (`herramientas/qa/e2e.sh`) | **Sin correr.** Detiene el sistema y restaura la base al terminar: necesita una ventana acordada |

Datos en producción: 30 activos, 3 proveedores, 8 marcas, 12 modelos, 16 personas y 107 componentes.

Pendiente de fases anteriores: ver con datos reales en el navegador el aviso de duplicados, el campo de DPI/DNI y las pantallas de red y extensiones (estas se revisaron con datos simulados).
