# Fase D: unir duplicados y calidad de datos

Corte del 2026-12-10. Las fases A (orígenes del ingreso y orden de compra), B (sin duplicados desde Oracle) y C (red, IMEI y extensiones) están desplegadas; el detalle está en [estado](ESTADO.md). Las fases A y B evitan duplicados **nuevos**; la D permite unir los que **ya existen** o se confirmaron por error, y avisa de lo que falta por ordenar.

## Decisiones tomadas

| Tema | Decisión |
|---|---|
| Vista previa | Antes de unir se muestra un resumen de los registros afectados y cómo quedan. Sin confirmarlo no se une nada |
| Quién une | Compras: proveedores. ADMIN_TI: marcas, modelos, catálogo técnico y personas |
| Calidad de datos | Una pantalla para el responsable de cada catálogo y un apartado en el resumen semanal |
| Hostname | Se reutiliza y es único entre equipos en servicio. Se ofrece intercambiarlo entre dos equipos, y cada cambio queda en el historial del equipo |
| Personas | Únicas por correo corporativo, código de empleado (por país) y DPI/DNI. El documento completo solo lo ve ADMIN_TI y cada consulta queda en la auditoría |
| Órdenes de compra | No se gestionan en el sistema; solo se guarda su código en el ingreso |
| Doble clic | Resuelto antes de esta fase (clave de idempotencia en el cliente y el servidor). No hay nada que hacer |

Reglas que ya existen y se mantienen: unir mueve registros de todas las sedes, así que exige alcance global; el registro absorbido queda inactivo y apunta al destino, no se borra; la unión queda en la auditoría como `CATALOG_MERGE`.

## Qué existe y qué falta

| Pieza | Hoy | Falta |
|---|---|---|
| Marcas y catálogos genéricos | Unir con vista previa (`CatalogoGenerico::previaFusion` y `fusionar`, `MergeDialog.tsx`) | Que la vista previa muestre también los modelos gemelos que se unirán y las series que chocarían: hoy un choque termina en `CATALOG_MERGE_CONFLICT` sin decir cuál |
| Catálogo técnico | Unir (`ComponentCatalog::merge`), avisando solo cuántos activos lo usan | Vista previa con activos y modelos, igual a la de marcas |
| Modelos | Solo se unen al unir su marca | Unir dos modelos de la misma marca |
| Proveedores | Nada | Unir, para Compras |
| Personas | Nada | Unir, para ADMIN_TI. Es lo más delicado |
| Calidad de datos | Tarjeta en el panel (`DataQualityCard.tsx`, `GET /productividad/calidad-datos`), con marcas parecidas calculadas aparte en `Productividad::marcasSimilares` | Pantalla por responsable, con proveedores, modelos, componentes y personas parecidos, y un solo criterio: `NameSimilarity`, el mismo del alta |
| Resumen semanal | `WeeklyDigest` solo cuenta avisos abiertos | El apartado de calidad de datos, solo para quien puede corregirlos |
| Hostname | Único en Oracle (`UIX_ACTIVO_HOSTNAME_VIGENTE`). Al editar el activo o completarlo tras un ingreso, el cambio queda en el kardex | **Al entregar un equipo, el hostname cambia sin dejar rastro en el kardex** (`Movimientos.php`, «Cambio opcional de hostname»). Corregirlo y agregar el intercambio |

### Qué mueve cada unión

Llaves foráneas en producción, leídas el 2026-12-10:

- **Proveedor:** `INV_ACTIVO.PRV_Proveedor`, `INV_LICENCIA.LIC_Proveedor`, `PUR_GOODS_RECEIPT.GRC_PRV_SUPPLIER`.
- **Modelo:** `INV_ACTIVO.MOD_Modelo`, `INV_CONSUMIBLE_COMPATIBLE.MOD_Modelo`, `PUR_GOODS_RECEIPT_LINE.GRL_MOD_MODEL`, `CAT_MODEL_SPECIFICATION.MSP_MOD_MODEL`.
- **Persona:** `INV_MOVIMIENTO`, `INV_MOVIMIENTO_CONSUMIBLE`, `INV_INSTALACION`, `INV_USUARIO` (todas por `PER_Persona`), `INV_MANTENIMIENTO.PER_Persona_Solicita`, `INV_ACTIVO.ACT_Responsable` e `INV_PERSONA.PER_Jefe`.
- **Kardex:** guarda la persona de origen y de destino sin llave foránea. No se modifica nunca; la ficha del destino debe mostrar también el historial del registro absorbido.

`INV_PROVEEDOR`, `INV_MODELO` e `INV_PERSONA` no tienen columna que apunte al registro que las absorbió: hace falta una migración.

### Cuidados

- **Choques al mover:** el destino puede tener ya la misma fila (valor de fábrica de un modelo, consumible compatible). Se conserva la del destino y la vista previa lo dice.
- **Modelos de distinto tipo de activo:** no se unen.
- **Datos únicos del absorbido:** los índices de código de empleado, documento y correo de la persona no distinguen activos de inactivos. Para pasar un dato al destino, antes se quita del absorbido, y la auditoría guarda cuál era (el documento, enmascarado).
- **Active Directory:** la sincronización no debe volver a crear ni reactivar a la persona absorbida; revisar `PER_AD_GUID`, que es único.
- **Meses cerrados:** la foto contable no cambia al unir.
- **Dos uniones cruzadas a la vez:** bloquear siempre en el mismo orden, como `ComponentCatalog::merge`.

## Decisiones por tomar

Se responden antes de programar, una por una. Todas llevan recomendación. El prompt para retomar el trabajo está en [siguiente chat](PROMPT_SIGUIENTE_CHAT.md).

1. **¿Se puede deshacer una unión?** Recomiendo que no: vista previa, confirmación explícita y auditoría con el detalle de lo movido. Deshacer obliga a guardar cada fila movida y deja de ser fiable en cuanto alguien edita después.
2. **Si los dos registros tienen datos distintos (NIT, correo, teléfono, código), ¿cuáles quedan?** Recomiendo los del destino, completar sus vacíos con los del absorbido y permitir elegir campo por campo en la vista previa.
3. **Dos personas con cuenta de usuario cada una.** Recomiendo no unirlas hasta desactivar una de las cuentas: las cuentas las administra otro rol, y así nadie gana accesos al unir.
4. **Personas de países distintos o con DPI/DNI distinto.** Recomiendo impedirlo: son dos personas, o un dato mal escrito que se corrige primero.
5. **¿Qué ve cada responsable en la pantalla de calidad?** Recomiendo: Compras, proveedores parecidos o sin NIT; ADMIN_TI, el resto (marcas, modelos, componentes y personas parecidos, equipos sin serie o características, IP fuera de rango, extensiones sin aparato).
6. **Pares parecidos que son distintos de verdad.** Recomiendo un botón «Son distintos» que no los vuelva a mostrar y guarde quién y cuándo.
7. **Intercambio de hostname: ¿quién y cuándo?** Recomiendo TI y técnicos, entre dos equipos en servicio de sus sedes, en una sola operación y con registro en los dos equipos.

## Orden propuesto

1. Hostname: rastro en la entrega e intercambio. Es lo más pequeño y corrige una falla real.
2. Modelos y proveedores: migración, unir y vista previa; vista previa del catálogo técnico y de los choques de marcas.
3. Personas.
4. Pantalla de calidad de datos y apartado del resumen semanal.
5. Suite completa una vez, documentación, commit y despliegue.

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

Pendiente de fases anteriores: ver con datos reales en el navegador el aviso de duplicados, el campo de DPI/DNI y las pantallas de red y extensiones (estas se revisaron con datos simulados). Lo que falta antes del uso real está en [pendientes](PENDIENTES.md).
