# Prompt para el siguiente chat (optimizaciones y mínimos de stock)

Copiar desde la línea siguiente y pegar en un chat nuevo de Claude Code abierto en `C:\sis-inventario-ti\SW-INV-TI-PHP`.

---

Continúa el proyecto Inventario TI. Lee primero `CLAUDE.md`, `docs/PLAN_MEJORAS.md` (filas 10 a 13 y la sección «Optimizaciones pendientes»), `docs/ESTADO.md` (última sección) y `docs/ARQUITECTURA.md`. Las mejoras 1 a 9 están hechas y desplegadas (última ventana: 2026-12-01, respaldo `inventario_20261201_154821.dmp`), pero sin commit: lo primero es preguntarme si hago el commit y el push de lo ya desplegado. Completa las mejoras 10, 11, 12 y 13 en este orden: 11, 12, 10 y 13.

Reglas que no cambian:
- Solo Docker: no hay PHP, Python ni Node en el equipo. Red solo por Wi-Fi sin cable para descargas, despliegues o push. Antes de cualquier operación de red, comprueba con `Get-NetAdapter` que no hay un adaptador cableado activo. Nada corporativo: ni la CA de la red ni escaneos o configuraciones en la LAN.
- Git como J4GS10, sin coautores. Commit y push solo con mi confirmación, sin incluir `img-errores/`.
- No imprimas secretos.
- Producción es el único entorno. Cada ventana de producción (desplegar, pruebas contra producción, cambios de configuración) va con mi confirmación previa. `pruebas_produccion.sh` respalda, toma una huella, restaura y compara.
- La suite masiva corre una sola vez al final. Por lote, solo comprobaciones estáticas: PHPStan, unitarias sin red, tsc, eslint y vitest.
- Código en inglés y por capas: dominio, casos de uso, repositorios y controladores delgados. Documentación, commits y textos en español. La app en es, en e it.
- Los códigos de error de la API no cambian; los nuevos se traducen en `api_errors`.
- Seguridad en dos capas: `Alcance::lectura` en la aplicación y VPD en Oracle (`PoliticasVpd`). Toda escritura lleva idempotencia, versión de fila donde ya la hay, kardex y auditoría. Una pantalla que carga datos usa `useLiveRefresh` o `useLiveTick`.
- Cada rol ve solo lo que trabaja: sin botones apagados ni avisos de permisos.
- Nada se decide en silencio. Si una operación afecta algo relacionado, pregúntame en el mismo diálogo.

Trabajo:

1. **Mejora 11: mínimos y avisos de stock que defino yo.** Quiero decidir si recibo avisos de que algo se está acabando y cuál es el mínimo permitido, para consumibles, equipos en bodega, licencias, garantías y lo demás que yo defina.
   - Antes de programar, hazme en una sola pregunta las decisiones de la sección 11 del plan:
     - quién fija los mínimos;
     - si los avisos son por usuario, por rol o ambos;
     - los canales (correo o aviso en la app);
     - qué otras cosas incluir;
     - si el mínimo de equipos va por tipo o por modelo.
   - Parte de lo que ya existe y no lo dupliques: `CON_Stock_Minimo`, `EventoNotificacion::STOCK_BAJO` con su `ReglaNotificacion`, `STOCK_BAJO` en `Reportes` (bandeja de atención), el umbral fijo de licencias al 80 % en `Productividad::dashboard` y los 90 días de garantías.
   - La migración debe tener reversa.
   - Las preferencias y los mínimos quedan en la auditoría.
   - El aviso solo se manda al cruzar el umbral, más un resumen periódico si sigue bajo.
2. **Mejora 12: calidad.**
   - Corrige el contraste en Configuración (`.css-1lzey6p`).
   - Estabiliza la prueba e2e de AD, que depende del orden, y la toma en iPhone.
   - Escribe la prueba e2e de evidencias: entrega, foto en «Evidencias (opcional)» y verla en Trazabilidad.
   - Agrega «Tomar foto» al terminar la devolución en el escáner, con el código del operador.
   - En `herramientas/qa/auditoria_ux.cjs`, espacia los inicios de sesión para no chocar con el límite por minuto (en la última corrida `auditor` y `sysadmin` dieron 429) y excluye de «botones sin nombre» el `input` oculto de los `Select` de MUI (`MuiSelect-nativeInput`).
3. **Mejora 10: rendimiento.**
   - Agrega cabeceras de caché o caché en Redis a los catálogos, invalidadas por Mercure.
   - Junta o cachea por alcance las consultas de los indicadores del panel.
   - Verifica el alcance de la consulta de licencias por agotar.
   - Mide el p95 por ruta en el registro del proxy y propónme, sin aplicarlo, si conviene subir `FRANKENPHP_WORKERS` de 4 a 8, con la memoria y las sesiones de Oracle revisadas.
4. **Ventana final, con mi confirmación:**
   - despliegue;
   - integración de los módulos tocados;
   - e2e de lo nuevo;
   - auditoría UX con `herramientas/qa/auditoria_ux.cjs` en la imagen de e2e, con la clave de las cuentas de prueba solo en el entorno, sin escribirla en archivos (te la doy en el chat); crea antes la cuenta `barridoti` si te lo apruebo;
   - nota en `ESTADO.md` y estado en la tabla de `PLAN_MEJORAS.md`.
5. **Mejora 13: antes del uso real.** Recuérdame y pregúntame una por una:
   - desactivar las cuentas de prueba;
   - cambiar la clave compartida;
   - fijar el nombre DNS o la IP de `FRONTEND_BASE_URL` (hoy .105, el equipo está en .124);
   - el commit y el push.
