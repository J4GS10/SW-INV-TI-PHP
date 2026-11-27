# Plan de mejoras (auditoría del 2026-11-27)

Resultado de la auditoría de producción: **72/100, lanzable con salvedades**. No hay bloqueantes para operar (seguridad del lado del servidor y VPD, escrituras idempotentes, migraciones con reversa, ventanas con restauración y huella). Lo que sigue son las mejoras acordadas con el usuario, en el orden en que se aplican. Cada una se cierra con sus criterios de aceptación en verde y una nota en [ESTADO.md](ESTADO.md).

| # | Mejora | Prioridad | Estado |
|---|---|---|---|
| 1 | Borradores de formularios | Alta | Pendiente |
| 2 | Crear persona y área dentro del formulario | Alta | Pendiente |
| 3 | Teléfono con código de país y número separados | Alta | Pendiente |
| 4 | Detalle completo de cada movimiento en la trazabilidad | Alta | Pendiente |
| 5 | Resistencia ante datos inválidos (sondeo y esquemas) | Media | Pendiente |
| 6 | Ayudas en pantalla | Media | Pendiente |
| 7 | Verificación completa al final | Cierre | Pendiente |

## Reglas para todas

- Código en inglés y por capas (dominio, casos de uso, repositorios, controladores delgados); textos, documentación y commits en español; la app en es/en/it.
- Solo Docker; producción es el único entorno; cada ventana de producción con confirmación del usuario; la suite masiva una sola vez al final.
- Los códigos de error de la API (`{"detail": CODE}`) no cambian; los nuevos se traducen en `api_errors`.
- Cada rol ve solo lo que trabaja: sin botones apagados ni avisos de permisos.
- Toda escritura sigue con idempotencia, versión de fila (`If-Match`) donde ya la hay, kardex y auditoría.
- Nada se decide en silencio por el usuario: si una operación afecta algo relacionado, se pregunta en el mismo diálogo (como la devolución con su software).

## 1. Borradores de formularios

**Problema.** Ningún formulario guarda su avance. El diálogo solo pregunta antes de descartar con Esc o clic afuera, y el aviso al salir de la página existe en 2 pantallas (`useUnsavedChanges`). Si la página se recarga, vence la sesión, se cierra para ir a crear un dato que falta o falla la red, lo escrito se pierde.

**Solución.**
- Hook común `useFormDraft(clave, form)` en `frontend/src/hooks/`: guarda lo escrito en `localStorage` mientras se edita (con un retardo corto), por formulario y por usuario (`borrador:<usuario>:<formulario>[:<id>]`), con fecha y versión del formulario.
- Al abrir de nuevo: aviso «Tiene un borrador de hace N minutos» con *Continuar* o *Descartar*. Se borra al guardar con éxito o al descartar.
- Nunca se guardan secretos (contraseñas, claves de licencia, códigos de operador, credenciales) ni archivos: esos campos quedan fuera del borrador.
- Caduca a los 7 días; si el formulario cambió de versión, el borrador se descarta con aviso.
- Aplicar primero a: ingreso a bodega (`GoodsReceiptFormPage`), alta y edición de activo (`AssetDialog`), alta de empleado y entrega (`EntregaPuestoForm`), mantenimiento (`MaintenanceDialog`), persona (`PersonDialog`), proveedor (`ProviderDialog`), consumible (`ConsumableDialog`), tipo de activo (`AssetTypeDialog`). Extender `useUnsavedChanges` a esas pantallas.

**Aceptación.** Pruebas del hook (guardar, restaurar, descartar, caducar, excluir secretos, separar por usuario). Prueba de navegador: llenar un ingreso, recargar la página, continuar el borrador y guardar sin reescribir nada.

## 2. Crear persona y área dentro del formulario

**Problema.** La entrega y la asignación (`EntregaPuestoForm`, `AssignmentDialog`) y el mantenimiento (`MaintenanceDialog`, quién lo pide) no permiten crear la persona o el área que falta: hay que salir y se pierde lo escrito. Hoy se crea en línea: opciones de catálogos con `CatalogField` (solo ADMIN_TI), el proveedor en el ingreso a bodega y el modelo en el componente.

**Solución.**
- En el selector de persona y en el de área, opción «+ Crear persona “<texto>”» / «+ Crear área», visible solo para quien puede crearlas.
- Abre un formulario corto encima (sin cerrar el de abajo), con las mismas reglas del negocio: persona con departamento, cargo, sede dentro del alcance, correo sugerido y duplicados avisados; área con su ubicación (sede, edificio, nivel) dentro del alcance.
- Al guardar, la nueva queda elegida en el formulario de abajo, con todo lo escrito intacto (y además protegido por el borrador del punto 1).
- Reutilizar `PersonDialog` y el alta de área existentes; sin duplicar validaciones.

**Aceptación.** Prueba de navegador: empezar una entrega, crear la persona y el área desde los selectores, terminar la entrega y ver la persona creada con su sede y el kardex de la entrega.

## 3. Teléfono con código de país y número separados

**Problema.** `INV_PERSONA.PER_Telefono` (20) e `INV_PROVEEDOR.PRV_Telefono` (30) son texto libre: el servidor solo limita el largo, sin formato ni código de país, y la sincronización con Active Directory lo recorta a 20. Al 2026-11-27 ninguna de las 26 personas tiene teléfono: se puede cambiar sin migrar datos de personas.

**Solución.**
- Migración: columnas `PER_Telefono_Pais` (código de marcación, p. ej. `502`) y `PER_Telefono_Numero` (solo dígitos), igual para `PRV_`, y el valor completo en formato E.164 (`+50255551234`) calculado y guardado para buscar y exportar. Los valores existentes de proveedores se separan si empiezan con `+` y si no, quedan en el número con el código del país de su sede; la columna vieja se retira al final.
- Dominio: objeto de valor `Telefono` (código de país válido, largo del número según el país, solo dígitos) con pruebas; error `PHONE_INVALID` traducido.
- Frontend: un componente `PhoneField` con selector del código de país (bandera, nombre y `+código`), propuesto por el país de la sede (persona) o del proveedor, y el número con teclado numérico y su formato al escribir.
- Directorio (AD): separar el número que llega de AD en código y número; si no se puede, guardarlo en el número y avisar en el resumen de la sincronización, sin recortarlo.
- Fichas, actas y exportes muestran el formato internacional.

**Aceptación.** Pruebas del objeto de valor (válidos e inválidos por país), integración de personas y proveedores con teléfonos válidos e inválidos, y la sincronización de AD con números en varios formatos.

## 4. Detalle completo de cada movimiento en la trazabilidad

**Problema.** El historial (`KardexTimeline`) muestra tipo, fecha, quién, desde/hacia, motivo, cantidades y cambios de características, pero no deja abrir el movimiento. No se ve: la nota, el estado en que llegó el equipo, el ticket, las licencias liberadas o asignadas, la cuenta desde la que se autorizó con el código de operador (`KDX_Detalle.cuenta`, ya guardada), el acta ni los adjuntos o evidencias. La pantalla de Trazabilidad no tiene detalle por fila.

**Solución.**
- Panel de detalle del evento (clic en el historial o en una fila de Trazabilidad):
  - **Qué pasó:** tipo, fecha, equipo, desde → hacia, el antes y el después.
  - **Para qué:** motivo del catálogo y nota.
  - **Quién:** el que lo hizo o autorizó y, si fue con código, la cuenta desde la que se hizo (p. ej. «Ana Pérez, desde el escáner de bodega»).
  - **Qué implicó:** licencias, componentes, consumibles, estado del equipo y ticket.
  - **Documentos:** acta en el visor (sin descargar) y los adjuntos o evidencias del movimiento.
- Endpoint de detalle del evento si hace falta, respetando el alcance por sede y sin costos para los roles que no los ven.
- Filtros en Trazabilidad por persona, equipo, tipo, motivo, quién y fecha.

**Aceptación.** Prueba de integración del detalle (con y sin costos según el rol, con alcance por sede) y de navegador: devolver un equipo con el escáner, abrir el evento y ver autorizante, cuenta, motivo, licencias liberadas y el acta en el visor.

## 5. Resistencia ante datos inválidos

**Problema.** El servidor valida cada campo (`Validacion/Entrada`) y la herramienta de sondeo con datos mal escritos existe (`SONDEO=SI` en `pruebas_produccion.sh`), pero no hay registro de una corrida. En el frontend, ninguno de los 13 formularios con `react-hook-form` usa un esquema común (`zod` está instalado y sin uso).

**Solución.**
- Correr una vez `CONFIRMAR=SI SONDEO=SI bash herramientas/pruebas_produccion.sh` (ventana) y corregir todo lo que el sondeo deje en 5xx o acepte siendo inválido (`api/var/sondeo-entradas.jsonl`).
- Esquemas `zod` compartidos para los formularios largos (los mismos límites que el servidor: largos, formatos, rangos, fechas), con los mensajes en es/en/it.
- Casos de borde en las pruebas de integración de los módulos con más entrada: fechas futuras, montos negativos, textos al límite, Unicode, campos vacíos con espacios.

**Aceptación.** Sondeo sin 5xx y sin inválidos aceptados; los formularios largos validan con su esquema; pruebas en verde.

## 6. Ayudas en pantalla

**Problema.** 132 de 232 campos de texto (57 %) tienen ayuda (`helperText`) y solo 6 de 35 pantallas muestran la ayuda del módulo (`PageHeader` con `help`).

**Solución.**
- Ayuda del módulo (`help`) en las pantallas principales: activos, ingreso a bodega, entregas y movimientos, trazabilidad, mantenimiento, consumibles, catálogos, usuarios y configuración.
- Texto de ayuda en los campos que no son obvios (qué poner, en qué formato, para qué sirve), con ejemplo cuando ayude; revisar que el diseño en teléfono no tape los botones ni haga zoom al escribir.

**Aceptación.** Auditoría de UX (`herramientas/qa/auditoria_ux.cjs`) sin pantallas principales sin ayuda; revisión visual en teléfono.

## 7. Verificación completa al final

Una sola vez, con todo lo anterior desplegado: suite completa del backend contra producción (`pruebas_produccion.sh`), la suite de navegador completa (`e2e.sh`) en los cinco proyectos, PHPStan, tsc, eslint y vitest; luego commit y push con el resumen.
