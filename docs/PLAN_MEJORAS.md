# Plan de mejoras (auditoría del 2026-11-27)

Resultado de la auditoría de producción: **72/100, lanzable con salvedades**. No hay bloqueantes para operar (seguridad del lado del servidor y VPD, escrituras idempotentes, migraciones con reversa, ventanas con restauración y huella). Lo que sigue son las mejoras acordadas con el usuario, en el orden en que se aplican. Cada una se cierra con sus criterios de aceptación en verde y una nota en [ESTADO.md](ESTADO.md).

| # | Mejora | Prioridad | Estado |
|---|---|---|---|
| 1 | Borradores de formularios | Alta | Hecho y desplegado (2026-11-30, respaldo `inventario_20261130_141325.dmp`); prueba del borrador en verde en Chromium, Firefox y WebKit |
| 2 | Crear persona y área dentro del formulario | Alta | Hecho y desplegado (2026-11-30); `entrega.spec` en verde |
| 3 | Teléfono con código de país y número separados | Alta | Hecho y desplegado (2026-11-30, migración `Version20261130000000` aplicada); integración en verde |
| 4 | Detalle completo de cada movimiento en la trazabilidad | Alta | Hecho y desplegado (2026-11-30); `TrazabilidadTest` y `escaner.spec` en verde |
| 5 | Resistencia ante datos inválidos (sondeo y esquemas) | Media | Hecho y desplegado (2026-11-30): sondeo sin 5xx; el único inválido aceptado (código de etiqueta enorme) corregido |
| 6 | Ayudas en pantalla | Media | Hecho y desplegado (2026-11-30): auditoría UX sin pantallas principales sin ayuda, sin desborde en teléfono |
| 7 | Verificación completa al final | Cierre | Hecha el 2026-11-30 (ver ESTADO.md); falta commit y push |
| 8 | Evidencias (fotos, actas firmadas, reportes) por movimiento | Alta | Hecho y desplegado (2026-12-01, respaldo `inventario_20261201_154821.dmp`, migración `Version20261201000000`); `AdjuntosTest` y `TrazabilidadTest` en verde (15 pruebas, 244 aserciones) |
| 9 | Velocidad del panel | Media | Hecho y desplegado (2026-12-01): los 15 s eran un falso positivo; el panel muestra los últimos datos al instante |
| 10 | Rendimiento bajo carga simultánea | Media | Pendiente (ver «Optimizaciones pendientes») |
| 11 | Mínimos y avisos de stock definidos por el usuario | Alta | Pendiente; decisiones del usuario al empezar |
| 12 | Calidad pendiente (contraste, pruebas inestables, evidencias en navegador y en el escáner) | Media | Pendiente |
| 13 | Antes del uso real (cuentas de prueba, clave expuesta, dirección del servidor) | Alta | Pendiente; ventana con el usuario |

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

## Optimizaciones pendientes (análisis del 2026-12-01)

Prompt listo para continuarlas en un chat nuevo: [PROMPT_SIGUIENTE_CHAT.md](PROMPT_SIGUIENTE_CHAT.md).

Medido en producción: la API responde en 65–100 ms con el servidor caliente y sin arranque en frío tras 11 minutos sin uso; las pantallas cargan en 161 ms de mediana y 547 ms en el 10 % más lento. Lo que sigue es lo que conviene mejorar, de mayor a menor efecto.

### 10. Rendimiento bajo carga simultánea

- **Hecho el 2026-12-07:** la API pasó a 8 hilos y 4 CPU, medido con `resistencia.sh` (ver [estado](ESTADO.md)). Lo demás de este punto sigue abierto.
- **Picos de 2 a 4 s** en catálogos (`destinos-baja`, `formas-conteo`, `motivos-baja`) y en `atencion`: 14–18 peticiones en 72 h, todas a la vez, mientras corrían pruebas o se cargaban muchas pantallas en paralelo. Con 4 hilos de FrankenPHP, las peticiones esperan turno.
  - Medir otra vez con uso real (registro del proxy, p95 por ruta). Si se repite, subir `FRANKENPHP_WORKERS` de 4 a 8, revisando antes la memoria del contenedor y las sesiones de Oracle (`processes`/`sessions` de XE). Es un cambio de configuración de producción: necesita una ventana.
  - Catálogos que casi no cambian: respuesta con `ETag`/`Cache-Control: private, max-age` corto, o caché en Redis invalidada por el evento de Mercure del catálogo. Así el navegador no los vuelve a pedir en cada pantalla.
- **Indicadores del panel** (`Productividad::dashboard`): unas 12 consultas seguidas. Juntar las cuentas por estado, tipo y departamento en una o dos consultas, o guardarlas en Redis por alcance (rol + sede) durante 30–60 s, invalidadas por las escrituras de activos.
- **Licencias por agotar en el panel**: la consulta de `INV_LICENCIA` no pasa por `Alcance::lectura`. Verificar si las licencias son globales a propósito; si no, aplicar el alcance (VPD ya protege en la base).
- Lo que se descarga en el navegador está bien repartido (MUI 558 KB, app 280 KB, cada idioma por separado): no hace falta tocarlo.

### 11. Mínimos y avisos de stock definidos por el usuario

**Hoy existe:**
- Mínimo por consumible (`CON_Stock_Minimo`, en `ConsumableDialog`).
- Correo `stock_bajo` solo al cruzar el mínimo, con destinatarios configurables: `EventoNotificacion::STOCK_BAJO` con su `ReglaNotificacion` (activa, afectado, jefe, administradores).
- `STOCK_BAJO` en la bandeja de atención para TECNICO y COMPRAS.
- Umbrales fijos en el código: licencias al 80 % y garantías a 90 días.

**Lo que pidió el usuario:** poder decidir por cuenta propia si recibe avisos de que algo se está acabando, y cuál es el mínimo permitido, para consumibles, stock y lo demás que defina.

**Propuesta** (se confirma con el usuario antes de programar):
- **Mínimos configurables por cosa:**
  - consumible por sede (ya existe; agregar «cantidad sugerida para pedir»);
  - equipos disponibles en bodega por tipo de activo y sede (p. ej. «al menos 3 laptops en bodega en la sede X»), en una tabla nueva;
  - licencias por porcentaje o por cantidad libre, con 80 % como valor por defecto y uno propio por licencia;
  - días de aviso de garantía.
- **Preferencias de aviso por usuario** en Perfil → Notificaciones: qué eventos recibe (stock bajo, bodega bajo mínimo, licencias por agotar, garantías), por qué canal (correo, aviso dentro de la app) y de qué sedes o categorías, siempre dentro de su alcance. La regla del evento sigue mandando: si el administrador la apaga, nadie la recibe.
- **Recordatorio:** si sigue bajo el mínimo después de N días, un resumen diario o semanal en lugar de un correo por movimiento.
- **Avisos dentro de la app:** una campana con lo pendiente, alimentada por Mercure (hoy solo existe la bandeja de atención del panel).
- **Reglas:**
  - cada rol ve y configura solo lo que trabaja;
  - cambiar un mínimo queda en la auditoría;
  - los códigos de error nuevos se traducen;
  - textos en es/en/it.

**Decisiones del usuario al empezar:**
- quién puede fijar mínimos (ADMIN_TI, COMPRAS, el técnico de la sede);
- si los avisos son por usuario, por rol o ambos;
- los canales;
- qué cosas además de consumibles, equipos en bodega, licencias y garantías;
- si el mínimo de equipos se mide por tipo o por modelo.

**Aceptación:**
- pruebas de dominio del cálculo de «bajo mínimo» y del cruce de umbral (sin repetir el aviso);
- integración: guardar mínimos y preferencias con alcance por sede y roles;
- un aviso que llega solo a quien lo pidió;
- prueba de navegador para fijar un mínimo y ver el aviso.

### 12. Calidad pendiente

- **Contraste** insuficiente en Configuración (`.css-1lzey6p`, señalado por la auditoría UX).
- **Pruebas inestables:**
  - la prueba e2e de Active Directory depende del orden;
  - la toma física en iPhone (WebKit) falla a veces.
- **Evidencias en el navegador:** prueba e2e que entrega un equipo, sube una foto en «Evidencias (opcional)» y la ve en el detalle del movimiento en Trazabilidad.
- **Escáner:** su flujo de devolución no tiene el paso de evidencias. Hoy se suben desde el detalle del evento con el código del operador. Agregar «Tomar foto» al terminar la devolución.
- **Auditoría UX:** falta la cuenta `barridoti`. En la corrida del 2026-12-01, `auditor` y `sysadmin` quedaron sin revisar por el límite de inicios de sesión por minuto (429): espaciar los inicios de sesión en `auditoria_ux.cjs`. La medida «botones sin nombre» cuenta el `input` oculto de los `Select` de MUI (`MuiSelect-nativeInput`, `aria-hidden`): excluirlo de la medida.

### 13. Antes del uso real

- Desactivar las cuentas de prueba, o volver a exigirles MFA (la excepción vence el 2027-02-28).
- Cambiar la clave compartida que se escribió en el chat.
- `FRONTEND_BASE_URL` apunta a .105 y el equipo está en .124. Definir un nombre DNS o una IP fija: los enlaces de los correos dependen de esto.
- Hacer el commit y el push de todo lo desplegado, con la confirmación del usuario.

## Pruebas completas del 2026-12-02 (caja blanca, caja negra y recorrido)

Resultado: PHPStan sin errores; 181 unitarias del backend; tsc, eslint y vitest (121); integración 419 pruebas (1 fallo de la prueba, corregido); navegador 168 bien, 7 mal (2 de accesibilidad reales, 5 de las pruebas), todo diagnosticado. Sin fallas de lógica de negocio. Producción restaurada a limpio con huella idéntica.

### 14. Accesibilidad — hecho y desplegado (2026-12-02)

- La campana de avisos: el nombre accesible empieza con el número de la insignia (WCAG 2.5.3).
- El indicador «cargando» de las tablas tiene nombre (axe aria-progressbar-name), 26 pantallas.
- Verificado: `movil.spec` y `login.spec` en Chromium, Firefox, WebKit, Android y iPhone (48 pruebas en verde).

### 15. Flujo y experiencia de uso — hecho y desplegado (2026-12-02)

- **Avisos que no se apilan:** `preventDuplicate` en el proveedor de avisos.
- **Alta del empleado desde «Nuevo usuario»** (decisión del usuario: «Permitir crear persona»): SUPER_ADMIN y ADMIN_SEGURIDAD crean la persona que falta con el mismo formulario de Personas y queda elegida. `POST /org/personas` admite IAM; editar y dar de baja siguen siendo solo de TI. Integración: `OrganizacionTest::testIamCreaLaPersonaQueFaltaPeroNoLaEdita`; navegador: recorrido 1b.
- **Primer ingreso con 2FA:** «Paso N de 3» (clave, segundo factor, códigos) con barra con nombre; 2 pasos si no hubo clave temporal. Recorrido 2 lo comprueba.
- **Política de contraseñas visible:** la lista marca también «sin 4 iguales», «sin secuencias de 4» y «sin su usuario», igual que el servidor; la clave generada siempre las cumple (`utils/password.test.ts`).
- **Guías que tapaban un formulario empezado (hallazgo del recorrido):** con las preferencias cargando, la guía de la pantalla se abría encima de lo que la persona ya escribía y le quitaba el foco. Ahora no se abre sola si ya tocó, tecleó o escribió algo; queda en «¿Cómo se hace?».
- **«Por completar» en vivo:** cargaba una vez; ahora usa `useLiveRefresh` y conserva lo escrito. (Pendiente de desplegar y de la corrida final.)

### 16. Mantenimiento de pruebas — hecho

- `TareasTest` valida cada tarea registrada contra el programador; solo fija las críticas (purga y mantenimiento de seguridad cada 6 h, avisos de umbral cada 15 min) y la cola de correo según `OUTBOX_POLL_SECONDS`.

### 17. Rendimiento y operación

- Hecho: `var/` de la suite en un volumen de Docker por corrida y límite de memoria (`SUITE_MEMORIA`, 3 GB por defecto) en `pruebas_produccion.sh`.
- Por medir: el sondeo (`SONDEO=SI`) con el volumen.
- Cada ventana detiene producción 20–40 minutos: planificarlas fuera de horario.

### 18. Recorrido completo — validado (2026-12-02)

`qa/e2e/pruebas/recorrido` con 6 cuentas nuevas creadas en la interfaz y la clave de prueba: 8 de 8 en verde. Kardex del equipo: RECEPCION → ESPECIFICACION ×3 → CAMBIO_DATOS → ASIGNACION → TRANSFERENCIA → MANTENIMIENTO_ENTRADA → MANTENIMIENTO_SALIDA → DEVOLUCION → baja aprobada por otro ADMIN_TI; cadena íntegra.

### 19. Para considerar (sin decidir)

- **Completar una unidad deja una línea de kardex por dato** (cada especificación y la serie). Es trazable, pero la hoja de vida se alarga; se podría agrupar el alta de datos en un solo evento con el detalle.
- **Tras cada restauración el migrador vuelve a crear la política `INV_RLS_ESCRITURA` de `ALR_NOTIFICATION`**: el respaldo Data Pump no la trae. Con el sistema detenido no hay riesgo, pero conviene revisar por qué no viaja en el respaldo.
- **Falta validar:** la suite completa de navegador e integración una vez más con todo lo desplegado; `resistencia.sh`; la auditoría UX con capturas.
